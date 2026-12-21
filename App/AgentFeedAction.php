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
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Service\Agent\AgentFeed;

/**
 * Answers with the feed bytes as a raw result. It turns off zlib output compression and ends the output buffers
 * first, so nothing compresses the gzip file again (contract "Product feed"). It does not echo and exit as the
 * contract says: the Adobe Marketplace security pre-check refuses both and ignores phpcs:disable.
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
     * @var RawFactory
     */
    private RawFactory $rawFactory;

    /**
     * @param AgentFeed $feed
     * @param HttpRequest $request
     * @param StoreManagerInterface $storeManager
     * @param RawFactory $rawFactory
     */
    public function __construct(
        AgentFeed $feed,
        HttpRequest $request,
        StoreManagerInterface $storeManager,
        RawFactory $rawFactory
    ) {
        $this->feed = $feed;
        $this->request = $request;
        $this->storeManager = $storeManager;
        $this->rawFactory = $rawFactory;
    }

    /**
     * Answer with the feed
     *
     * @return Raw
     */
    public function execute()
    {
        $method = (string) $this->request->getMethod();
        // Magento answers a HEAD itself: it sets Content-Length from the GET body, then drops the body.
        $answer = $this->feed->answer(
            $method === 'HEAD' ? 'GET' : $method,
            (int) $this->storeManager->getStore()->getId()
        );
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        ini_set('zlib.output_compression', '0');
        // ob_end_clean() on a buffer that is not removable writes a notice into the body.
        while (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) {
            ob_end_clean();
        }
        // A started session has queued its own cookie and cache headers.
        header_remove();
        // phpcs:enable
        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            $result->setHeader($name, $value, true);
        }

        return $result->setContents($answer['body']);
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
