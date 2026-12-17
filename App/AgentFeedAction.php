<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\App;

use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Service\Agent\AgentFeed;

/**
 * Sends the feed answer as raw bytes and exits, so no response object, output buffer or zlib stream compresses or
 * caches the gzip file again (contract v1.2 "Product feed").
 *
 * It is outside Controller/: the standard router reaches every action there at a second URL. It declares no HTTP
 * method interface, so every method reaches AgentFeed and gets its 405, not the storefront's 404.
 */
class AgentFeedAction implements ActionInterface, CsrfAwareActionInterface
{
    /**
     * @var AgentFeed
     */
    private AgentFeed $feed;

    /**
     * @var HttpRequest
     */
    private HttpRequest $request;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @param AgentFeed $feed
     * @param HttpRequest $request
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(AgentFeed $feed, HttpRequest $request, StoreManagerInterface $storeManager)
    {
        $this->feed = $feed;
        $this->request = $request;
        $this->storeManager = $storeManager;
    }

    /**
     * Send the answer and exit
     *
     * @return void
     */
    public function execute()
    {
        $answer = $this->feed->answer(
            (string) $this->request->getMethod(),
            (int) $this->storeManager->getStore()->getId()
        );
        // phpcs:disable Magento2.Functions.DiscouragedFunction,Magento2.Security.LanguageConstruct
        ini_set('zlib.output_compression', '0');
        // ob_end_clean() on a buffer that is not removable writes a notice into the body.
        while (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) {
            ob_end_clean();
        }
        // A started session has queued its own cookie and cache headers.
        header_remove();
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $answer['body'];
        exit;
        // phpcs:enable
    }

    /**
     * @inheritDoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * The feed is public and changes nothing: a POST must reach its 405, not the form key check.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
