<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Controller\Router;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;
use Monei\MoneiPayment\App\AgentFeedAction;
use Monei\MoneiPayment\Service\Agent\AgentFeed as Feed;

/**
 * Routes `{store view base URL}monei-agent-feed.jsonl.gz` (contract v1.2 "Product feed") to the feed action.
 * The path info is the path after the store view's base URL, so `index.php/` and the store code are already off.
 */
class AgentFeed implements RouterInterface
{
    /**
     * @var ActionFactory
     */
    private ActionFactory $actionFactory;

    /**
     * @param ActionFactory $actionFactory
     */
    public function __construct(ActionFactory $actionFactory)
    {
        $this->actionFactory = $actionFactory;
    }

    /**
     * Match the feed path
     *
     * @param RequestInterface $request
     * @return ActionInterface|null
     */
    public function match(RequestInterface $request)
    {
        // The CMS router trims the path info the same way.
        if (trim((string) $request->getPathInfo(), '/') !== Feed::FILE) {
            return null;
        }

        return $this->actionFactory->create(AgentFeedAction::class);
    }
}
