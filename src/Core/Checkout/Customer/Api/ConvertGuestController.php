<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Api;

use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractConvertGuestRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractSendPasswordRecoveryMailRoute;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SuccessResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Package('checkout')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class ConvertGuestController
{
    /**
     * @internal
     *
     * @param EntityRepository<CustomerCollection> $customerRepository
     */
    public function __construct(
        private readonly EntityRepository $customerRepository,
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly AbstractConvertGuestRoute $convertGuestRoute,
        private readonly AbstractSendPasswordRecoveryMailRoute $sendPasswordRecoveryMailRoute,
    ) {
    }

    #[Route(path: '/api/_action/customer-convert/{customerId}', name: 'api.action.customer.convert', methods: ['POST'])]
    public function convert(#[\SensitiveParameter] Request $request, Context $context, string $customerId): SuccessResponse
    {
        /** @var CustomerEntity|null $customer */
        $customer = $this->customerRepository->search(new Criteria([$customerId]), $context)->first();

        if (!$customer instanceof CustomerEntity) {
            throw CustomerException::customerNotFoundByIdException($customerId);
        }

        $salesChannelContext = $this->getSalesChannelContext($customer->getSalesChannelId(), $request, $context, $customerId);

        $requestBag = new RequestDataBag();
        $requestBag->set('password', $request->request->getString('password') ?: Random::getAlphanumericString(16));
        $this->convertGuestRoute->convertGuest($requestBag, $salesChannelContext, $customer);

        if ($request->request->has('password')) {
            return new SuccessResponse();
        }

        $requestBag->remove('password');
        $requestBag->set('email', $customer->getEmail());
        $requestBag->set('storefrontUrl', $this->getSalesChannelDomain($salesChannelContext));
        $this->sendPasswordRecoveryMailRoute->sendRecoveryMail($requestBag, $salesChannelContext);

        return new SuccessResponse();
    }

    private function getSalesChannelContext(
        string $salesChannelId,
        Request $request,
        Context $originalContext,
        string $customerId
    ): SalesChannelContext {
        return $this->contextService->get(
            new SalesChannelContextServiceParameters(
                $salesChannelId,
                Random::getAlphanumericString(32),
                $request->headers->get(PlatformRequest::HEADER_LANGUAGE_ID),
                $request->attributes->get(SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID),
                null,
                $originalContext,
                $customerId
            )
        );
    }

    private function getSalesChannelDomain(SalesChannelContext $context): string
    {
        $domains = $context->getSalesChannel()->getDomains();

        $filtered = $domains?->filter(
            fn (SalesChannelDomainEntity $domain) => $domain->getLanguageId() === $context->getCustomer()?->getLanguageId()
        );

        $domain = $filtered?->first() ?? $domains?->first();

        if (!$domain instanceof SalesChannelDomainEntity) {
            throw CustomerException::salesChannelDomainNotFound($context->getSalesChannel()->getId());
        }

        return $domain->getUrl();
    }
}
