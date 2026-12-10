<?php
namespace Apie\DoctrineEntityDatalayer;

use Apie\Core\ApieLib;
use Apie\Core\Attributes\OverwriteAfterPersist;
use Apie\Core\BoundedContext\BoundedContextId;
use Apie\Core\Context\ApieContext;
use Apie\Core\Datalayers\ApieDatalayerWithEtag;
use Apie\Core\Datalayers\ApieDatalayerWithFilters;
use Apie\Core\Datalayers\DataLayerMetadata;
use Apie\Core\Datalayers\Lists\EntityListInterface;
use Apie\Core\Entities\EntityInterface;
use Apie\Core\Entities\RequiresRecalculatingInterface;
use Apie\Core\Enums\ScalarType;
use Apie\Core\Exceptions\EntityNotFoundException;
use Apie\Core\Identifiers\IdentifierInterface;
use Apie\Core\Lists\StringSet;
use Apie\Core\Metadata\MetadataFactory;
use Apie\Core\TypeUtils;
use Apie\DoctrineEntityConverter\Entities\EntityVersionState;
use Apie\DoctrineEntityDatalayer\Exceptions\InsertConflict;
use Apie\DoctrineEntityDatalayer\Factories\DoctrineListFactory;
use Apie\DoctrineEntityDatalayer\Factories\EntityQueryFilterFactory;
use Apie\DoctrineEntityDatalayer\IndexStrategy\IndexStrategyInterface;
use Apie\StorageMetadata\Attributes\GetSearchIndexAttribute;
use Apie\StorageMetadata\Attributes\PropertyAttribute;
use Apie\StorageMetadata\DomainToStorageConverter;
use Apie\StorageMetadata\Interfaces\StorageDtoInterface;
use Apie\StorageMetadataBuilder\Interfaces\HasIndexInterface;
use Apie\StorageMetadataBuilder\Interfaces\RootObjectInterface;
use Apie\TypeConverter\ReflectionTypeFactory;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityIdentityCollisionException;
use Doctrine\ORM\Mapping\ClassMetadata;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionProperty;

class DoctrineEntityDatalayer implements ApieDatalayerWithFilters, ApieDatalayerWithEtag
{
    private ?EntityManagerInterface $entityManager = null;

    private bool $logged = false;

    public function __construct(
        private readonly OrmBuilder $ormBuilder,
        private readonly DomainToStorageConverter $domainToStorageConverter,
        private readonly IndexStrategyInterface $entityReindexer,
        private readonly DoctrineListFactory $doctrineListFactory
    ) {
    }

    private function getEntityManager(): EntityManagerInterface
    {
        if (!isset($this->entityManager) || !$this->entityManager->isOpen()) {
            $this->entityManager = $this->ormBuilder->createEntityManager();
            $log = $this->ormBuilder->getLogEntity();
            if ($log) {
                $this->upsert($log, new BoundedContextId('core'));
            }
        }

        return $this->entityManager;
    }

    /**
     * @param ReflectionClass<covariant EntityInterface> $class
     * @return ReflectionClass<covariant StorageDtoInterface>
     */
    public function toDoctrineClass(ReflectionClass $class, ?BoundedContextId $boundedContextId = null): ReflectionClass
    {
        $doctrineEntityClass = $this->ormBuilder->toDoctrineClass($class, $boundedContextId);
        if (!$this->logged) {
            $log = $this->ormBuilder->getLogEntity();
            if ($log) {
                $this->upsert($log, new BoundedContextId('core'));
            }
            $this->logged = true;
        }
        return $doctrineEntityClass;
    }

    /**
     * @see EntityQueryFilterFactory
     */
    public function getOrderByColumns(ReflectionClass $class, BoundedContextId $boundedContextId): ?StringSet
    {
        $doctrineEntityClass = $this->toDoctrineClass($class, $boundedContextId);
        $list = [];
        if (in_array(RequiresRecalculatingInterface::class, $class->getInterfaceNames())) {
            $list[] = 'dateToRecalculate';
        }
        $list[] = 'createdAt';
        $list[] = 'updatedAt';
        foreach ($doctrineEntityClass->getProperties(ReflectionProperty::IS_PUBLIC) as $publicProperty) {
            foreach ($publicProperty->getAttributes(PropertyAttribute::class, ReflectionAttribute::IS_INSTANCEOF) as $publicPropertyAttribute) {
                $metadata = MetadataFactory::getModificationMetadata(
                    $publicProperty->getType() ?? ReflectionTypeFactory::createReflectionType('mixed'),
                    new ApieContext()
                );

                if (in_array($metadata->toScalarType(true), ScalarType::PRIMITIVES)) {
                    $list[] = $publicPropertyAttribute->newInstance()->propertyName;
                }
                break;
            }
        }
        return new StringSet($list);
    }

    public function getFilterColumns(ReflectionClass $class, BoundedContextId $boundedContextId): StringSet
    {
        $doctrineEntityClass = $this->ormBuilder->toDoctrineClass($class);
        $list = [];
        foreach ($doctrineEntityClass->getProperties(ReflectionProperty::IS_PUBLIC) as $publicProperty) {
            if (str_starts_with($publicProperty->name, 'search_')) {
                foreach ($publicProperty->getAttributes(GetSearchIndexAttribute::class) as $publicPropertyAttribute) {
                    $list[] = substr($publicProperty->name, strlen('search_'));
                }
            }
        }
        return new StringSet($list);
    }

    public function all(ReflectionClass $class, ?BoundedContextId $boundedContextId = null): EntityListInterface
    {
        return $this->doctrineListFactory->createFor(
            $class,
            $this->toDoctrineClass($class, $boundedContextId),
            $boundedContextId ?? new BoundedContextId('unknown')
        );
    }

    public function find(IdentifierInterface $identifier, ?BoundedContextId $boundedContextId = null): EntityInterface
    {
        $entityManager = $this->getEntityManager();
        $domainClass = $identifier->getReferenceFor();
        $doctrineEntityClass = $this->toDoctrineClass($domainClass, $boundedContextId)->name;
        $doctrineEntity = $entityManager->find($doctrineEntityClass, $identifier->toNative());
        if (!($doctrineEntity instanceof StorageDtoInterface)) {
            throw new EntityNotFoundException($identifier);
        }
        assert($doctrineEntity instanceof RootObjectInterface);
        DoctrineUtils::loadAllProxies($doctrineEntity);
        return $this->domainToStorageConverter->createDomainObject($doctrineEntity);
    }

    /**
     * @template T of EntityInterface
     * @param IdentifierInterface<T> $identifier
     */
    public function getMetadata(
        IdentifierInterface $identifier,
        ?BoundedContextId $boundedContextId = null
    ): DataLayerMetadata {
        $entityManager = $this->getEntityManager();
        $doctrineEntityClass = $this->toDoctrineClass($identifier->getReferenceFor(), $boundedContextId);
        $doctrineEntity = $entityManager->find($doctrineEntityClass->name, $identifier->toNative());
        if (!($doctrineEntity instanceof StorageDtoInterface)) {
            throw new EntityNotFoundException($identifier);
        }

        $createdAt = $this->getDoctrineProperty($doctrineEntity, 'createdAt');
        $updatedAt = $this->getDoctrineProperty($doctrineEntity, 'updatedAt');
        $createdVersion = $this->getDoctrineProperty($doctrineEntity, 'internalApieVersion');
        $updatedVersion = $this->getDoctrineProperty($doctrineEntity, 'lastUpdateApieVersion');
        if (!is_string($createdAt) || !is_string($updatedAt) || !is_string($createdVersion) || !is_string($updatedVersion)) {
            throw new \UnexpectedValueException('Stored entity metadata has an unexpected type.');
        }

        return new DataLayerMetadata(
            $this->parseTimestamp($createdAt),
            $this->parseTimestamp($updatedAt),
            $createdVersion,
            $updatedVersion
        );
    }

    public function getEtag(ReflectionClass $class, BoundedContextId $boundedContextId): ?string
    {
        $entityManager = $this->getEntityManager();
        $metadata = $this->getVersionMetadata($entityManager);
        $connection = $entityManager->getConnection();
        $version = $connection->fetchOne(
            sprintf(
                'SELECT %s FROM %s WHERE %s = ? AND %s = ?',
                $connection->quoteSingleIdentifier($metadata->getColumnName('version')),
                $connection->quoteSingleIdentifier($metadata->getTableName()),
                $connection->quoteSingleIdentifier($metadata->getColumnName('boundedContextId')),
                $connection->quoteSingleIdentifier($metadata->getColumnName('resource'))
            ),
            [$boundedContextId->toNative(), $class->name]
        );

        return (string) ($version === false ? 0 : (int) $version);
    }

    /**
     * @return ClassMetadata<EntityVersionState>
     */
    private function getVersionMetadata(EntityManagerInterface $entityManager): ClassMetadata
    {
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $classMetadata) {
            if (is_subclass_of($classMetadata->getName(), EntityVersionState::class)) {
                return $classMetadata;
            }
        }
        throw new \UnexpectedValueException('Could not find the apie_version entity.');
    }

    /**
     * Atomically increments the operation counter for a resource class in a bounded context.
     * The (bounded context, resource) pair is the primary key, so concurrent first inserts
     * conflict and fall back to the atomic UPDATE instead of losing an increment.
     *
     * @param ReflectionClass<covariant EntityInterface> $domainClass
     */
    private function incrementVersion(ReflectionClass $domainClass, ?BoundedContextId $boundedContextId): void
    {
        $entityManager = $this->getEntityManager();
        $metadata = $this->getVersionMetadata($entityManager);
        $connection = $entityManager->getConnection();
        $table = $connection->quoteSingleIdentifier($metadata->getTableName());
        $contextColumn = $connection->quoteSingleIdentifier($metadata->getColumnName('boundedContextId'));
        $resourceColumn = $connection->quoteSingleIdentifier($metadata->getColumnName('resource'));
        $versionColumn = $connection->quoteSingleIdentifier($metadata->getColumnName('version'));
        $now = ApieLib::getPsrClock()->now()->format('U.u');
        $key = [$boundedContextId?->toNative() ?? 'unknown', $domainClass->name];
        $updatedAtColumn = $connection->quoteSingleIdentifier($metadata->getColumnName('updatedAt'));
        $update = sprintf(
            'UPDATE %1$s SET %2$s = %2$s + 1, %5$s = ? WHERE %3$s = ? AND %4$s = ?',
            $table,
            $versionColumn,
            $contextColumn,
            $resourceColumn,
            $updatedAtColumn
        );
        $updateParams = [$now, ...$key];
        if ($connection->executeStatement($update, $updateParams) > 0) {
            return;
        }
        $insertColumns = [
            $contextColumn,
            $resourceColumn,
            $versionColumn,
            $connection->quoteSingleIdentifier($metadata->getColumnName('createdAt')),
            $updatedAtColumn,
        ];
        try {
            $connection->executeStatement(
                sprintf(
                    'INSERT INTO %s (%s) VALUES (?, ?, 1, ?, ?)',
                    $table,
                    implode(', ', $insertColumns)
                ),
                [...$key, $now, $now]
            );
        } catch (UniqueConstraintViolationException) {
            $connection->executeStatement($update, $updateParams);
        }
    }

    private function getDoctrineProperty(StorageDtoInterface $entity, string $property): mixed
    {
        if (!property_exists($entity, $property)) {
            throw new \UnexpectedValueException(sprintf('Stored entity is missing the "%s" metadata field.', $property));
        }

        return (new ReflectionProperty($entity, $property))->getValue($entity);
    }

    private function parseTimestamp(string $timestamp): DateTimeImmutable
    {
        $result = DateTimeImmutable::createFromFormat('U.u', $timestamp);
        if (!$result) {
            throw new \UnexpectedValueException('Stored entity metadata contains an invalid timestamp.');
        }

        return $result;
    }
    
    public function persistNew(EntityInterface $entity, ?BoundedContextId $boundedContextId = null): EntityInterface
    {
        $entityManager = $this->getEntityManager();
        $identifier = $entity->getId();
        $domainClass = $identifier->getReferenceFor();
        /** @var class-string<StorageDtoInterface> $doctrineEntityClass */
        $doctrineEntityClass = $this->toDoctrineClass($domainClass, $boundedContextId)->name;
        $doctrineEntity = $this->domainToStorageConverter->createStorageObject(
            $entity,
            new ReflectionClass($doctrineEntityClass)
        );

        try {
            $entityManager->persist($doctrineEntity);
            $entityManager->flush();
        } catch (UniqueConstraintViolationException|EntityIdentityCollisionException $uniqueConstraintViolation) {
            throw new InsertConflict($uniqueConstraintViolation);
        }
        $this->incrementVersion($domainClass, $boundedContextId);
        if (TypeUtils::findAttributes(new ReflectionClass($entity), OverwriteAfterPersist::class)) {
            $this->domainToStorageConverter->injectExistingDomainObject(
                $entity,
                $doctrineEntity
            );
        }
        if ($doctrineEntity instanceof HasIndexInterface) {
            $this->entityReindexer->updateIndex($doctrineEntity, $entity);
        }
        
        return $entity;
    }
    
    public function persistExisting(EntityInterface $entity, ?BoundedContextId $boundedContextId = null): EntityInterface
    {
        $entityManager = $this->getEntityManager();
        $identifier = $entity->getId();
        $domainClass = $identifier->getReferenceFor();
        $doctrineEntityClass = $this->toDoctrineClass($domainClass, $boundedContextId)->name;
        /** @var (StorageDtoInterface&RootObjectInterface)|null $doctrineEntity */
        $doctrineEntity = $entityManager->find($doctrineEntityClass, $identifier->toNative());
        if (!$doctrineEntity) {
            throw new EntityNotFoundException($identifier);
        }
        $this->domainToStorageConverter->injectExistingStorageObject(
            $entity,
            $doctrineEntity
        );
        $entityManager->persist($doctrineEntity);
        $entityManager->flush();
        $this->incrementVersion($domainClass, $boundedContextId);
        if (TypeUtils::findAttributes(new ReflectionClass($entity), OverwriteAfterPersist::class)) {
            $this->domainToStorageConverter->injectExistingDomainObject(
                $entity,
                $doctrineEntity
            );
        }
        if ($doctrineEntity instanceof HasIndexInterface) {
            $this->entityReindexer->updateIndex($doctrineEntity, $entity);
        }
        return $entity;
    }

    public function removeExisting(EntityInterface $entity, ?BoundedContextId $boundedContextId = null): void
    {
        $entityManager = $this->getEntityManager();
        $identifier = $entity->getId();
        $domainClass = $identifier->getReferenceFor();
        $doctrineEntityClass = $this->toDoctrineClass($domainClass, $boundedContextId)->name;
        /** @var (StorageDtoInterface&RootObjectInterface)|null $doctrineEntity */
        $doctrineEntity = $entityManager->find($doctrineEntityClass, $identifier->toNative());
        if (!$doctrineEntity) {
            throw new EntityNotFoundException($identifier);
        }
        $entityManager->remove($doctrineEntity);
        $entityManager->flush();
        $this->incrementVersion($domainClass, $boundedContextId);
    }

    public function upsert(EntityInterface $entity, ?BoundedContextId $boundedContextId): EntityInterface
    {
        $entityManager = $this->getEntityManager();
        $identifier = $entity->getId();
        $domainClass = $identifier->getReferenceFor();
        $doctrineEntityClass = $this->toDoctrineClass($domainClass, $boundedContextId);
        /** @var (StorageDtoInterface&RootObjectInterface)|null $doctrineEntity */
        $doctrineEntity = $entityManager->find($doctrineEntityClass->name, $identifier->toNative());
        if ($doctrineEntity) {
            $this->domainToStorageConverter->injectExistingStorageObject(
                $entity,
                $doctrineEntity
            );
        } else {
            $doctrineEntity = $this->domainToStorageConverter->createStorageObject(
                $entity,
                $doctrineEntityClass
            );
        }
        $entityManager->persist($doctrineEntity);
        $entityManager->flush();
        $this->incrementVersion($domainClass, $boundedContextId);
        if (TypeUtils::findAttributes(new ReflectionClass($entity), OverwriteAfterPersist::class)) {
            $this->domainToStorageConverter->injectExistingDomainObject(
                $entity,
                $doctrineEntity
            );
        }
        if ($doctrineEntity instanceof HasIndexInterface) {
            $this->entityReindexer->updateIndex($doctrineEntity, $entity);
        }
        return $entity;
    }
}
