<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types = 1);

namespace SprykerTest\Glue\CompanyUsersRestApi\Helper;

use Codeception\Module;
use Codeception\Stub;
use Generated\Shared\Transfer\CompanyBusinessUnitTransfer;
use Generated\Shared\Transfer\CompanyRoleCollectionTransfer;
use Generated\Shared\Transfer\CompanyRoleTransfer;
use Generated\Shared\Transfer\CompanyTransfer;
use Generated\Shared\Transfer\CompanyUserTransfer;
use Generated\Shared\Transfer\PermissionCollectionTransfer;
use Spryker\Zed\CompanyUserStorage\Communication\Plugin\Event\Subscriber\CompanyUserStorageEventSubscriber;
use Spryker\Zed\Customer\Business\CustomerBusinessFactory;
use Spryker\Zed\Customer\CustomerDependencyProvider;
use Spryker\Zed\Customer\Dependency\Client\CustomerToStorageRedisClientInterface;
use SprykerTest\ApiPlatform\Helper\ApiLoginHelper;
use SprykerTest\Client\Permission\Helper\PermissionStorageHelper;
use SprykerTest\Client\Queue\Helper\QueueHelper;
use SprykerTest\Shared\CompanyUser\Helper\CompanyUserHelper;
use SprykerTest\Shared\Customer\Helper\CustomerDataHelper;
use SprykerTest\Shared\Testify\Helper\DependencyHelperTrait;
use SprykerTest\Shared\Testify\Helper\LocatorHelperTrait;
use SprykerTest\Zed\Company\Helper\CompanyHelper;
use SprykerTest\Zed\CompanyBusinessUnit\Helper\CompanyBusinessUnitHelper;
use SprykerTest\Zed\CompanyRole\Helper\CompanyRoleHelper;
use SprykerTest\Zed\Permission\Helper\PermissionHelper;
use SprykerTest\Zed\Publisher\Helper\PublishHelper;

/**
 * The company-user identity every company-scoped storefront resource is scoped by, arranged once
 * for all the suites that need one.
 *
 * Two things are load-bearing and easy to lose:
 *
 * - The company user has to be **published** before the request. The identity subscriber resolves
 *   the `id_company_user` claim (a uuid) to the integer id, the company id and the business unit id
 *   through `spy_company_user_storage`, and an unpublished company user reaches the providers with
 *   a uuid only — which is the "no company user selected" branch resources answer `403` for.
 *   {@see haveUnpublishedCompanyUserForNewCustomer()} is the seam for testing exactly that branch.
 * - Creating a company saves its default company roles, whose post-save plugin invalidates the
 *   customer through the *StorageRedis* client, which the host lane has no Redis for.
 *   {@see stubCustomerStorageInvalidation()} is why the arrange does not die on `Class "Redis" not
 *   found`.
 */
class CompanyUserDataHelper extends Module
{
    use DependencyHelperTrait;
    use LocatorHelperTrait;

    /**
     * @uses \Spryker\Shared\Company\CompanyConfig::STATUS_APPROVED
     */
    protected const string COMPANY_STATUS_APPROVED = 'approved';

    protected const string COMPANY_USER_ENTITY_CREATED_EVENT = 'Entity.spy_company_user.create';

    /**
     * @uses \Spryker\Shared\Event\EventConstants::EVENT_QUEUE
     */
    protected const string EVENT_QUEUE_NAME = 'event';

    protected const string BUSINESS_UNIT_IBAN = 'DE89370400440532013000';

    protected const string BUSINESS_UNIT_BIC = 'COBADEFFXXX';

    /**
     * @uses \Spryker\Client\CompanyUser\Plugin\Permission\SeeCompanyUsersPermissionPlugin::KEY
     */
    protected const string PERMISSION_SEE_COMPANY_USERS = 'SeeCompanyUsersPermissionPlugin';

    /**
     * A published company user, authenticated for the next request — the identity nearly every
     * company-scoped scenario opens with.
     */
    public function arrangeAuthenticatedCompanyUser(): CompanyUserTransfer
    {
        return $this->authenticateAsCompanyUser($this->haveCompanyUserForNewCustomer());
    }

    /**
     * The same identity carrying the permissions the resource under test checks. Zed reads a
     * company user's permissions off the company roles it is assigned, so this persists the real
     * chain rather than stubbing the permission check.
     *
     * @param array<class-string<\Spryker\Shared\PermissionExtension\Dependency\Plugin\PermissionPluginInterface>> $permissionPluginClasses
     */
    public function arrangeAuthenticatedCompanyUserWithPermissions(array $permissionPluginClasses): CompanyUserTransfer
    {
        return $this->authenticateAsCompanyUser(
            $this->haveCompanyUserForNewCustomerWithPermissions($permissionPluginClasses),
        );
    }

    /**
     * The permissioned identity, deliberately **not** authenticated - for a test that needs a second
     * company user it is not acting as.
     *
     * @param array<class-string<\Spryker\Shared\PermissionExtension\Dependency\Plugin\PermissionPluginInterface>> $permissionPluginClasses
     */
    public function haveCompanyUserForNewCustomerWithPermissions(array $permissionPluginClasses): CompanyUserTransfer
    {
        $companyUserTransfer = $this->haveUnpublishedCompanyUserForNewCustomer();

        $this->grantPermissionsThroughCompanyRole($companyUserTransfer, $permissionPluginClasses);
        $this->publishCompanyUserToStorage($companyUserTransfer);

        return $companyUserTransfer;
    }

    /**
     * Authenticated but never published, so the identity subscriber cannot resolve the claim and
     * the providers see a company user without a company.
     */
    public function arrangeAuthenticatedCompanyUserWithoutStorage(): CompanyUserTransfer
    {
        return $this->authenticateAsCompanyUser($this->haveUnpublishedCompanyUserForNewCustomer());
    }

    /**
     * A published company user that is deliberately **not** authenticated: a test asserting on a
     * missing or invalid token must not fight an Authorization header the arrange step already set,
     * and a test about a second company user needs one it is not acting as.
     */
    public function haveCompanyUserForNewCustomer(): CompanyUserTransfer
    {
        $companyUserTransfer = $this->haveUnpublishedCompanyUserForNewCustomer();

        $this->publishCompanyUserToStorage($companyUserTransfer);

        return $companyUserTransfer;
    }

    /**
     * A published company user of a company that already exists — for the scenarios needing two
     * colleagues rather than two unrelated companies.
     */
    public function haveCompanyUserForNewCustomerInCompany(CompanyTransfer $companyTransfer): CompanyUserTransfer
    {
        $companyUserTransfer = $this->buildCompanyUser($companyTransfer);

        $this->publishCompanyUserToStorage($companyUserTransfer);

        return $companyUserTransfer;
    }

    public function haveUnpublishedCompanyUserForNewCustomer(): CompanyUserTransfer
    {
        return $this->buildCompanyUser($this->haveApprovedCompany());
    }

    public function haveApprovedCompany(): CompanyTransfer
    {
        $this->stubCustomerStorageInvalidation();

        return $this->getCompanyHelper()->haveActiveCompany([
            CompanyTransfer::STATUS => static::COMPANY_STATUS_APPROVED,
        ]);
    }

    /**
     * Fills `spy_company_user_storage`, which the identity subscriber reads to turn the
     * `id_company_user` claim uuid into the integer id, company id and business unit id every
     * company-scoped endpoint is scoped by.
     *
     * Two steps beyond the usual publish, because CompanyUserStorage publishes the old way — an
     * event subscriber rather than a publisher plugin:
     *
     * - `EventHelper::_before()` replaces the whole subscriber collection with the single
     *   `PublisherSubscriber`, so the project's `CompanyUserStorageEventSubscriber` has to be put
     *   back or its listener never sees the entity-change event.
     * - That subscriber queues with a null queue name, so its message lands on the default `event`
     *   queue, and the publish helper drains only the queues named `publish*`. The in-memory adapter
     *   keeps a consumed message, so the queue is purged afterwards.
     */
    public function publishCompanyUserToStorage(CompanyUserTransfer $companyUserTransfer): void
    {
        $publishHelper = $this->getPublishHelper();

        $publishHelper->registerEventSubscribers([new CompanyUserStorageEventSubscriber()]);
        $publishHelper->publishEntities(
            static::COMPANY_USER_ENTITY_CREATED_EVENT,
            [$companyUserTransfer->getIdCompanyUserOrFail()],
        );

        $this->getLocator()->queue()->facade()->startTask(static::EVENT_QUEUE_NAME);
        $this->getQueueHelper()->getInMemoryQueueAdapter()->purgeQueue(static::EVENT_QUEUE_NAME);
    }

    /**
     * Zed reads a company user's permissions off the company roles it is assigned, so granting one
     * means persisting the permission, a role carrying it, and the assignment — the real chain, with
     * nothing stubbed.
     *
     * @param array<class-string<\Spryker\Shared\PermissionExtension\Dependency\Plugin\PermissionPluginInterface>> $permissionPluginClasses
     */
    public function grantPermissionsThroughCompanyRole(
        CompanyUserTransfer $companyUserTransfer,
        array $permissionPluginClasses,
    ): void {
        if ($permissionPluginClasses === []) {
            return;
        }

        $permissionCollectionTransfer = new PermissionCollectionTransfer();

        foreach ($permissionPluginClasses as $permissionPluginClass) {
            /** @var \Spryker\Shared\PermissionExtension\Dependency\Plugin\PermissionPluginInterface $permissionPlugin */
            $permissionPlugin = new $permissionPluginClass();
            $permissionCollectionTransfer->addPermission($this->getPermissionHelper()->havePermission($permissionPlugin));
        }

        $companyRoleTransfer = $this->getCompanyRoleHelper()->haveCompanyRole([
            CompanyRoleTransfer::FK_COMPANY => $companyUserTransfer->getFkCompanyOrFail(),
            CompanyRoleTransfer::PERMISSION_COLLECTION => $permissionCollectionTransfer,
        ]);

        $this->getCompanyRoleHelper()->assignCompanyRolesToCompanyUser(
            $companyUserTransfer->setCompanyRoleCollection(
                (new CompanyRoleCollectionTransfer())->addRole($companyRoleTransfer),
            ),
        );
    }

    /**
     * The one permission the company-users resource checks: without it a company user sees only
     * itself in the collection. The storefront reads permissions out of storage rather than off the
     * company role, so the suite needs {@see \SprykerTest\Client\Permission\Helper\PermissionStorageHelper}.
     */
    public function grantSeeCompanyUsersPermission(): void
    {
        $this->getPermissionStorageHelper()->grantPermissionKeys([static::PERMISSION_SEE_COMPANY_USERS]);
    }

    protected function buildCompanyUser(CompanyTransfer $companyTransfer): CompanyUserTransfer
    {
        $customerTransfer = $this->getCustomerDataHelper()->haveCustomer();

        $companyBusinessUnitTransfer = $this->getCompanyBusinessUnitHelper()->haveCompanyBusinessUnit([
            CompanyBusinessUnitTransfer::FK_COMPANY => $companyTransfer->getIdCompanyOrFail(),
            CompanyBusinessUnitTransfer::IBAN => static::BUSINESS_UNIT_IBAN,
            CompanyBusinessUnitTransfer::BIC => static::BUSINESS_UNIT_BIC,
        ]);

        $companyUserTransfer = $this->getCompanyUserHelper()->haveCompanyUser([
            CompanyUserTransfer::CUSTOMER => $customerTransfer,
            CompanyUserTransfer::FK_CUSTOMER => $customerTransfer->getIdCustomer(),
            CompanyUserTransfer::FK_COMPANY => $companyTransfer->getIdCompanyOrFail(),
            CompanyUserTransfer::FK_COMPANY_BUSINESS_UNIT => $companyBusinessUnitTransfer->getIdCompanyBusinessUnitOrFail(),
            CompanyUserTransfer::IS_ACTIVE => true,
        ]);

        return $companyUserTransfer
            ->setCustomer($customerTransfer)
            ->setCompany($companyTransfer)
            ->setCompanyBusinessUnit($companyBusinessUnitTransfer);
    }

    /**
     * Creating a company saves its default company roles, whose post-save plugin invalidates the
     * customer in storage through the *StorageRedis* client — which `SqliteStorageHelper` does not
     * cover, it only redirects the generic Storage client — so the host lane dies on
     * `Class "Redis" not found`. Scoped to the one factory that resolves it; a bare key would be
     * registered for every module that spells it the same way.
     */
    protected function stubCustomerStorageInvalidation(): void
    {
        /** @var \Spryker\Zed\Customer\Dependency\Client\CustomerToStorageRedisClientInterface $storageRedisClientStub */
        $storageRedisClientStub = Stub::makeEmpty(CustomerToStorageRedisClientInterface::class);

        $this->getDependencyHelper()->setDependency(
            CustomerDependencyProvider::CLIENT_STORAGE_REDIS,
            $storageRedisClientStub,
            CustomerBusinessFactory::class,
        );

        // setDependency() writes the container globals but leaves the factories' static container
        // cache alone - and the Customer container is already built by then, from haveCustomer().
        $this->getDependencyHelper()->clearFactoryContainerCache();
    }

    /**
     * Authenticates the next request as an already-arranged company user. Named apart from
     * {@see \SprykerTest\ApiPlatform\Helper\ApiLoginHelper::actingAsCompanyUser()}, which it
     * delegates to, because both are actor actions.
     */
    public function authenticateAsCompanyUser(CompanyUserTransfer $companyUserTransfer): CompanyUserTransfer
    {
        $this->getApiLoginHelper()->actingAsCompanyUser(
            $companyUserTransfer->getCustomerOrFail(),
            $companyUserTransfer,
        );

        return $companyUserTransfer;
    }

    protected function getApiLoginHelper(): ApiLoginHelper
    {
        /** @var \SprykerTest\ApiPlatform\Helper\ApiLoginHelper $apiLoginHelper */
        $apiLoginHelper = $this->getModule('\\' . ApiLoginHelper::class);

        return $apiLoginHelper;
    }

    protected function getCompanyHelper(): CompanyHelper
    {
        /** @var \SprykerTest\Zed\Company\Helper\CompanyHelper $companyHelper */
        $companyHelper = $this->getModule('\\' . CompanyHelper::class);

        return $companyHelper;
    }

    protected function getCompanyBusinessUnitHelper(): CompanyBusinessUnitHelper
    {
        /** @var \SprykerTest\Zed\CompanyBusinessUnit\Helper\CompanyBusinessUnitHelper $companyBusinessUnitHelper */
        $companyBusinessUnitHelper = $this->getModule('\\' . CompanyBusinessUnitHelper::class);

        return $companyBusinessUnitHelper;
    }

    protected function getCompanyUserHelper(): CompanyUserHelper
    {
        /** @var \SprykerTest\Shared\CompanyUser\Helper\CompanyUserHelper $companyUserHelper */
        $companyUserHelper = $this->getModule('\\' . CompanyUserHelper::class);

        return $companyUserHelper;
    }

    protected function getCompanyRoleHelper(): CompanyRoleHelper
    {
        /** @var \SprykerTest\Zed\CompanyRole\Helper\CompanyRoleHelper $companyRoleHelper */
        $companyRoleHelper = $this->getModule('\\' . CompanyRoleHelper::class);

        return $companyRoleHelper;
    }

    protected function getPermissionHelper(): PermissionHelper
    {
        /** @var \SprykerTest\Zed\Permission\Helper\PermissionHelper $permissionHelper */
        $permissionHelper = $this->getModule('\\' . PermissionHelper::class);

        return $permissionHelper;
    }

    protected function getCustomerDataHelper(): CustomerDataHelper
    {
        /** @var \SprykerTest\Shared\Customer\Helper\CustomerDataHelper $customerDataHelper */
        $customerDataHelper = $this->getModule('\\' . CustomerDataHelper::class);

        return $customerDataHelper;
    }

    protected function getPublishHelper(): PublishHelper
    {
        /** @var \SprykerTest\Zed\Publisher\Helper\PublishHelper $publishHelper */
        $publishHelper = $this->getModule('\\' . PublishHelper::class);

        return $publishHelper;
    }

    protected function getPermissionStorageHelper(): PermissionStorageHelper
    {
        /** @var \SprykerTest\Client\Permission\Helper\PermissionStorageHelper $permissionStorageHelper */
        $permissionStorageHelper = $this->getModule('\\' . PermissionStorageHelper::class);

        return $permissionStorageHelper;
    }

    protected function getQueueHelper(): QueueHelper
    {
        /** @var \SprykerTest\Client\Queue\Helper\QueueHelper $queueHelper */
        $queueHelper = $this->getModule('\\' . QueueHelper::class);

        return $queueHelper;
    }
}
