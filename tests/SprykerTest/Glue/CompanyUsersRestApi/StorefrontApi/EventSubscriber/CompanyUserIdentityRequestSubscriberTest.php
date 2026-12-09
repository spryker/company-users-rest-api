<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

namespace SprykerTest\Glue\CompanyUsersRestApi\StorefrontApi\EventSubscriber;

use Codeception\Stub;
use Codeception\Test\Unit;
use Generated\Shared\Transfer\CompanyUserStorageTransfer;
use Generated\Shared\Transfer\CustomerTransfer;
use Spryker\ApiPlatform\EventSubscriber\IdentityRequestSubscriber;
use Spryker\Client\CompanyUserStorage\CompanyUserStorageClientInterface;
use Spryker\Glue\CompanyUsersRestApi\Api\Storefront\EventSubscriber\CompanyUserIdentityRequestSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Auto-generated group annotations
 *
 * @group SprykerTest
 * @group Glue
 * @group CompanyUsersRestApi
 * @group StorefrontApi
 * @group EventSubscriber
 * @group CompanyUserIdentityRequestSubscriberTest
 * Add your own group annotations below this line
 */
class CompanyUserIdentityRequestSubscriberTest extends Unit
{
    protected const int ID_CUSTOMER = 11;

    protected const int ID_COMPANY_USER = 22;

    protected const int ID_COMPANY = 33;

    protected const int ID_COMPANY_BUSINESS_UNIT = 44;

    protected const string COMPANY_USER_UUID = 'c0ffee00-0000-4000-8000-000000000001';

    protected const string CUSTOMER_REFERENCE = 'DE--11';

    public function testGivenCompanyUserClaimWhenHandlingRequestThenPutsTheCompanyUserWithTheCustomerIdOnTheCustomerOfTheRequest(): void
    {
        // Arrange
        $request = $this->createRequest([IdentityRequestSubscriber::ATTRIBUTE_OAUTH_IDENTITY_CLAIMS => ['id_company_user' => static::COMPANY_USER_UUID]]);

        // Act
        $this->createSubscriber()->onKernelRequest($this->createRequestEvent($request));

        // Assert
        $companyUserTransfer = $request->attributes->get('CustomerTransfer')->getCompanyUserTransferOrFail();
        $this->assertSame(static::ID_COMPANY_USER, $companyUserTransfer->getIdCompanyUser());
        $this->assertSame(static::ID_COMPANY, $companyUserTransfer->getFkCompany());
        $this->assertSame(static::ID_COMPANY_BUSINESS_UNIT, $companyUserTransfer->getFkCompanyBusinessUnit());
        $this->assertSame(static::ID_CUSTOMER, $companyUserTransfer->getFkCustomer());
    }

    public function testGivenNoCompanyUserClaimWhenHandlingRequestThenTheCustomerOfTheRequestHasNoCompanyUser(): void
    {
        // Arrange
        $request = $this->createRequest([IdentityRequestSubscriber::ATTRIBUTE_OAUTH_IDENTITY_CLAIMS => ['customer_reference' => static::CUSTOMER_REFERENCE]]);

        // Act
        $this->createSubscriber()->onKernelRequest($this->createRequestEvent($request));

        // Assert
        $this->assertNull($request->attributes->get('CustomerTransfer')->getCompanyUserTransfer());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function createRequest(array $attributes): Request
    {
        $customerTransfer = (new CustomerTransfer())
            ->setIdCustomer(static::ID_CUSTOMER)
            ->setCustomerReference(static::CUSTOMER_REFERENCE);

        return new Request([], [], ['CustomerTransfer' => $customerTransfer] + $attributes);
    }

    protected function createSubscriber(): CompanyUserIdentityRequestSubscriber
    {
        $companyUserStorageClientStub = Stub::makeEmpty(CompanyUserStorageClientInterface::class, [
            'findCompanyUserByMapping' => (new CompanyUserStorageTransfer())
                ->setIdCompanyUser(static::ID_COMPANY_USER)
                ->setIdCompany(static::ID_COMPANY)
                ->setIdCompanyBusinessUnit(static::ID_COMPANY_BUSINESS_UNIT),
        ]);

        return new CompanyUserIdentityRequestSubscriber($companyUserStorageClientStub);
    }

    protected function createRequestEvent(Request $request): RequestEvent
    {
        return new RequestEvent(Stub::makeEmpty(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
