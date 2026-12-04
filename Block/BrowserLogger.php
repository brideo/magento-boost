<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Block;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Element\Context;

/**
 * UpturnStudio_Boost
 *
 * Adds the browser-logs capture script (view/frontend/web/js/browser-logger.js) to every
 * storefront page in developer mode, unless boost.json sets "browser_logs": false. A plain
 * same-origin <script src> with data attributes: no RequireJS, no inline JS, so it works on Luma
 * and Hyvä and satisfies a strict script-src 'self' CSP. Renders nothing outside developer mode.
 */
class BrowserLogger extends AbstractBlock
{
    public const ROUTE = 'boost/browserlogs/index';

    public function __construct(
        Context $context,
        private readonly State $appState,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly DirectoryList $directoryList,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _toHtml()
    {
        if (!self::isEnabled($this->appState, $this->directoryList)) {
            return '';
        }
        $escaper = $this->_escaper;
        return sprintf(
            '<script src="%s" data-endpoint="%s" data-token="%s"></script>',
            $escaper->escapeUrl($this->getViewFileUrl('UpturnStudio_Boost::js/browser-logger.js')),
            $escaper->escapeUrl($this->getUrl(self::ROUTE, ['_secure' => $this->getRequest()->isSecure()])),
            $escaper->escapeHtmlAttr(self::token($this->deploymentConfig))
        );
    }

    /** Developer mode and not switched off with "browser_logs": false in boost.json. */
    public static function isEnabled(State $appState, DirectoryList $directoryList): bool
    {
        if ($appState->getMode() !== State::MODE_DEVELOPER) {
            return false;
        }
        $file = $directoryList->getRoot() . '/boost.json';
        if (is_file($file)) {
            $config = json_decode((string) file_get_contents($file), true);
            if (is_array($config) && array_key_exists('browser_logs', $config) && $config['browser_logs'] === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * A stable per-install token (HMAC of the crypt key) so the endpoint only accepts posts from
     * pages this install rendered, without form keys (which break on full-page-cached pages).
     */
    public static function token(DeploymentConfig $deploymentConfig): string
    {
        $key = (string) $deploymentConfig->get(ConfigOptionsListConstants::CONFIG_PATH_CRYPT_KEY, '');
        return substr(hash_hmac('sha256', 'upturnstudio-boost-browser-logs', $key), 0, 32);
    }
}
