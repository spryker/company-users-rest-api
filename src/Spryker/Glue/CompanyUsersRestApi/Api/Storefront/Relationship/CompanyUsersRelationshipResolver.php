<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

namespace Spryker\Glue\CompanyUsersRestApi\Api\Storefront\Relationship;

use ApiPlatform\Metadata\ApiProperty;
use Generated\Api\Storefront\CompanyUsersStorefrontResource;
use Generated\Shared\Transfer\CompanyUserTransfer;
use ReflectionClass;
use ReflectionProperty;
use Spryker\ApiPlatform\Relationship\PerItemRelationshipResolverInterface;
use Spryker\Client\CompanyUser\CompanyUserClientInterface;
use Spryker\Client\CompanyUserStorage\CompanyUserStorageClientInterface;
use Spryker\Glue\CompanyUsersRestApi\Api\Storefront\Mapper\CompanyUsersResourceMapperInterface;
use Spryker\Service\Serializer\SerializerServiceInterface;

class CompanyUsersRelationshipResolver implements PerItemRelationshipResolverInterface
{
    protected const string MAPPING_TYPE_UUID = 'uuid';

    /**
     * @var array<string, string|null>
     */
    protected array $identifierPropertyNamesIndexedByClassName = [];

    public function __construct(
        protected CompanyUserStorageClientInterface $companyUserStorageClient,
        protected CompanyUserClientInterface $companyUserClient,
        protected CompanyUsersResourceMapperInterface $companyUsersResourceMapper,
        protected SerializerServiceInterface $serializer,
    ) {
    }

    /**
     * @param array<object> $parentResources
     * @param array<string, mixed> $context
     *
     * @return array<object>
     */
    public function resolve(array $parentResources, array $context): array
    {
        $allResources = [];

        foreach ($this->resolvePerItem($parentResources, $context) as $resources) {
            $allResources = array_merge($allResources, $resources);
        }

        return $allResources;
    }

    /**
     * @param array<object> $parentResources
     * @param array<string, mixed> $context
     *
     * @return array<string, array<object>>
     */
    public function resolvePerItem(array $parentResources, array $context): array
    {
        $result = [];

        foreach ($parentResources as $parentResource) {
            $companyUserUuid = $parentResource->companyUserUuid ?? null;
            $parentResourceIdentifier = $this->findParentResourceIdentifier($parentResource);

            if ($companyUserUuid === null || $parentResourceIdentifier === null) {
                continue;
            }

            $companyUserTransfer = $this->findCompanyUserByUuid($companyUserUuid);

            $result[$parentResourceIdentifier] = $companyUserTransfer !== null
                ? [$this->denormalizeToResource($companyUserTransfer)]
                : [];
        }

        return $result;
    }

    protected function findParentResourceIdentifier(object $parentResource): ?string
    {
        $className = $parentResource::class;

        if (!array_key_exists($className, $this->identifierPropertyNamesIndexedByClassName)) {
            $this->identifierPropertyNamesIndexedByClassName[$className] = $this->findIdentifierPropertyName($className);
        }

        $identifierPropertyName = $this->identifierPropertyNamesIndexedByClassName[$className];
        $identifier = $identifierPropertyName !== null ? $parentResource->{$identifierPropertyName} : null;

        return $identifier !== null ? (string)$identifier : null;
    }

    /**
     * @param class-string $className
     */
    protected function findIdentifierPropertyName(string $className): ?string
    {
        foreach ((new ReflectionClass($className))->getProperties(ReflectionProperty::IS_PUBLIC) as $reflectionProperty) {
            $apiPropertyAttribute = $reflectionProperty->getAttributes(ApiProperty::class)[0] ?? null;

            if ($apiPropertyAttribute?->newInstance()->isIdentifier()) {
                return $reflectionProperty->getName();
            }
        }

        return null;
    }

    protected function findCompanyUserByUuid(string $uuid): ?CompanyUserTransfer
    {
        $companyUserStorageTransfer = $this->companyUserStorageClient->findCompanyUserByMapping(
            static::MAPPING_TYPE_UUID,
            $uuid,
        );

        if ($companyUserStorageTransfer === null) {
            return null;
        }

        return $this->companyUserClient->getCompanyUserById(
            (new CompanyUserTransfer())->setIdCompanyUser($companyUserStorageTransfer->getIdCompanyUser()),
        );
    }

    protected function denormalizeToResource(CompanyUserTransfer $companyUserTransfer): CompanyUsersStorefrontResource
    {
        return $this->serializer->denormalize(
            $this->companyUsersResourceMapper->mapCompanyUserTransferToResourceData($companyUserTransfer),
            CompanyUsersStorefrontResource::class,
        );
    }
}
