<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Controller\Agent;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Service\Agent\AgentRoutes;

/**
 * A signed agent route. It also takes GET, so a GET gets the route's 405, not the storefront's 404.
 */
abstract class SignedRoute implements CsrfAwareActionInterface, HttpGetActionInterface, HttpPostActionInterface
{
    /**
     * The route's type: agent.quote or agent.order
     */
    protected const TYPE = '';

    /**
     * @var AgentRoutes
     */
    private AgentRoutes $routes;

    /**
     * @var HttpRequest
     */
    private HttpRequest $request;

    /**
     * @var JsonFactory
     */
    private JsonFactory $jsonFactory;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @param AgentRoutes $routes
     * @param HttpRequest $request
     * @param JsonFactory $jsonFactory
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        AgentRoutes $routes,
        HttpRequest $request,
        JsonFactory $jsonFactory,
        StoreManagerInterface $storeManager
    ) {
        $this->routes = $routes;
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->storeManager = $storeManager;
    }

    /**
     * Answer the call
     *
     * @return Json
     */
    public function execute()
    {
        $header = $this->request->getHeader('MONEI-Signature');
        $answer = $this->routes->dispatch(
            (string) $this->request->getMethod(),
            static::TYPE,
            (string) $this->request->getContent(),
            is_string($header) ? $header : '',
            (int) $this->storeManager->getStore()->getId()
        );
        $result = $this->jsonFactory->create();
        $result->setHttpResponseCode($answer['status']);
        $result->setHeader('Cache-Control', 'no-store', true);
        if ($answer['status'] === 405) {
            $result->setHeader('Allow', 'POST', true);
        }

        return $result->setData($answer['body']);
    }

    /**
     * @inheritDoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * The call has no form key: AgentRoutes checks its signature.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
