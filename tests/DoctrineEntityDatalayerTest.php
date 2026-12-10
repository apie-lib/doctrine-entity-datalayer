<?php
namespace Apie\Tests\DoctrineEntityDatalayer;

use Apie\Core\FileStorage\FileStorageFactory;
use Apie\Core\Indexing\Indexer;
use Apie\DoctrineEntityConverter\Factories\PersistenceLayerFactory;
use Apie\DoctrineEntityConverter\OrmBuilder as DoctrineEntityConverterOrmBuilder;
use Apie\DoctrineEntityDatalayer\DoctrineEntityDatalayer;
use Apie\DoctrineEntityDatalayer\EntityReindexer;
use Apie\DoctrineEntityDatalayer\Factories\DoctrineListFactory;
use Apie\DoctrineEntityDatalayer\Factories\EntityQueryFilterFactory;
use Apie\DoctrineEntityDatalayer\IndexStrategy\DirectIndexStrategy;
use Apie\DoctrineEntityDatalayer\OrmBuilder;
use Apie\Fixtures\BoundedContextFactory;
use Apie\Fixtures\Entities\UserWithAddress;
use Apie\Fixtures\ValueObjects\AddressWithZipcodeCheck;
use Apie\StorageMetadata\DomainToStorageConverter;
use PHPUnit\Framework\TestCase;

class DoctrineEntityDatalayerTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function it_can_store_a_domain_object_with_auto_migration()
    {
        $tempFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('doctrine-');
        if (!@mkdir($tempFolder)) {
            $this->markTestSkipped('Can not create temp folder ' . $tempFolder);
        }
        try {
            $entityPath = $tempFolder . DIRECTORY_SEPARATOR . 'entities';
            if (!@mkdir($entityPath)) {
                $this->markTestSkipped('Can not create entity folder ' . $entityPath);
            }
            $ormBuilder = new DoctrineEntityConverterOrmBuilder(
                new PersistenceLayerFactory(),
                BoundedContextFactory::createHashmap(),
                true
            );
            $ormBuilder = new OrmBuilder(
                $ormBuilder,
                buildOnce: true,
                runMigrations: true,
                devMode: true,
                cache: null,
                path: $entityPath,
                connectionConfig: [
                    'driver' => 'pdo_sqlite',
                    'memory' => true
                ]
            );
            $domainToStorageConverter = DomainToStorageConverter::create(FileStorageFactory::create());
            $doctrineListFactory = new DoctrineListFactory(
                $ormBuilder,
                new EntityQueryFilterFactory(),
                $domainToStorageConverter
            );
            $testItem = new DoctrineEntityDatalayer(
                $ormBuilder,
                $domainToStorageConverter,
                new DirectIndexStrategy(new EntityReindexer($ormBuilder, Indexer::create())),
                $doctrineListFactory
            );
            $entity = new UserWithAddress(
                AddressWithZipcodeCheck::fromNative([
                    'street' => 'Evergreen Terrace',
                    'streetNumber' => 742,
                    'zipcode' => '11111',
                    'city' => 'Springfield',
                ])
            );
            $idBeforePersist = $entity->getId()->toNative();
            $actual = $testItem->persistNew($entity);
            $this->assertEquals($idBeforePersist, $actual->getId()->toNative());
            $metadata = $testItem->getMetadata($entity->getId());
            $this->assertSame('1.0.0-RC3', $metadata->createdInApieVersion);
            $this->assertSame('1.0.0-RC3', $metadata->updatedInApieVersion);
            $this->assertEquals($metadata->createdAt, $metadata->updatedAt);
            $testItem->persistExisting($entity);
            $versions = $ormBuilder->createEntityManager()->getConnection()->fetchFirstColumn(
                'SELECT version FROM apie_version WHERE resource = ?',
                [UserWithAddress::class]
            );
            $this->assertSame([2], array_map('intval', $versions));
            $class = new \ReflectionClass(UserWithAddress::class);
            $context = new \Apie\Core\BoundedContext\BoundedContextId('unknown');
            $this->assertSame('2', $testItem->getEtag($class, $context));
        } finally {
            system('rm -rf '  . escapeshellarg($tempFolder));
        }
    }
}
