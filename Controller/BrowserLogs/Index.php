<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Controller\BrowserLogs;

use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Psr\Log\LoggerInterface;
use UpturnStudio\Boost\Block\BrowserLogger;

/**
 * UpturnStudio_Boost
 *
 * POST /boost/browserlogs - receives batches of console errors, uncaught exceptions, unhandled
 * rejections, failed resource loads and CSP violations from browser-logger.js (sent with
 * navigator.sendBeacon as text/plain JSON) and writes them to var/log/browser.log through the
 * UpturnStudio\Boost\Logger\BrowserLogger virtual type, which the browser-logs MCP tool reads.
 *
 * Developer mode only (404 otherwise), authenticated by the per-install token instead of a form
 * key so it keeps working on full-page-cached pages; payload and entry sizes are capped.
 */
class Index implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const MAX_BODY = 65536;
    private const MAX_ENTRIES = 50;
    private const MAX_FIELD = 4000;
    private const LEVELS = ['error' => 'error', 'warn' => 'warning', 'warning' => 'warning', 'info' => 'info', 'log' => 'info', 'debug' => 'debug'];

    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $rawFactory,
        private readonly State $appState,
        private readonly DirectoryList $directoryList,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Raw
    {
        $result = $this->rawFactory->create();
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate', true);
        $result->setHeader('X-Magento-Cache-Control', 'no-store', true);
        if (!BrowserLogger::isEnabled($this->appState, $this->directoryList)) {
            return $result->setHttpResponseCode(404)->setContents('');
        }

        $body = method_exists($this->request, 'getContent') ? (string) $this->request->getContent() : '';
        if ($body === '' || strlen($body) > self::MAX_BODY) {
            return $result->setHttpResponseCode(413)->setContents('');
        }
        $payload = json_decode($body, true);
        if (!is_array($payload)
            || !is_string($payload['token'] ?? null)
            || !hash_equals(BrowserLogger::token($this->deploymentConfig), $payload['token'])
        ) {
            return $result->setHttpResponseCode(403)->setContents('');
        }

        $page = $this->clean($payload['page'] ?? '', 500);
        $userAgent = $this->clean($payload['ua'] ?? '', 200);
        $entries = array_slice((array) ($payload['entries'] ?? []), 0, self::MAX_ENTRIES);
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $level = self::LEVELS[strtolower((string) ($entry['level'] ?? 'error'))] ?? 'error';
            $message = $this->clean($entry['message'] ?? '', self::MAX_FIELD);
            if ($message === '') {
                continue;
            }
            $context = array_filter([
                'type' => $this->clean($entry['type'] ?? '', 40),
                'url' => $page,
                'source' => $this->clean($entry['source'] ?? '', 500),
                'line' => is_numeric($entry['line'] ?? null) ? (int) $entry['line'] : null,
                'column' => is_numeric($entry['column'] ?? null) ? (int) $entry['column'] : null,
                'stack' => $this->clean($entry['stack'] ?? '', self::MAX_FIELD),
                'count' => is_numeric($entry['count'] ?? null) && (int) $entry['count'] > 1 ? (int) $entry['count'] : null,
                'user_agent' => $userAgent,
                'time' => $this->clean($entry['time'] ?? '', 40),
            ], static fn ($v) => $v !== null && $v !== '');
            $this->logger->log($level, $message, $context);
        }
        return $result->setHttpResponseCode(204)->setContents('');
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /** Authenticated by the install token in execute(), not by form key (FPC-safe). */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    private function clean(mixed $value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '';
        return mb_substr(trim($value), 0, $max);
    }
}
