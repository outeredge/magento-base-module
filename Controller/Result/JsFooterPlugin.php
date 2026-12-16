<?php
declare(strict_types=1);

namespace OuterEdge\Base\Controller\Result;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Response\HttpInterface as HttpResponseInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Layout;
use Magento\Store\Model\ScopeInterface;
use OuterEdge\Base\Model\Config\Source\CmpProvider;

/**
 * Plugin for putting all JavaScript tags to the end of body.
 */
class JsFooterPlugin extends \Magento\Theme\Controller\Result\JsFooterPlugin
{
    const XML_PATH_CMPPROVIDER = 'oe_base_cookierestriction/cmp/provider';

    private const XML_PATH_DEV_MOVE_JS_TO_BOTTOM = 'dev/js/move_script_to_bottom';

    private $oeScopeConfig;

    public function __construct(ScopeConfigInterface $scopeConfig)
     {
        $this->oeScopeConfig = $scopeConfig;
        parent::__construct($scopeConfig);
     }

    /**
     * Moves all JavaScript tags to the end of body if this feature is enabled.
     *
     * @param Layout $subject
     * @param Layout $result
     * @param HttpResponseInterface|ResponseInterface $httpResponse
     * @return Layout (That should be void, actually)
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterRenderResult(Layout $subject, Layout $result, ResponseInterface $httpResponse)
    {
        if (!$this->isDeferEnabled()) {
            return $result;
        }

        $content = (string)$httpResponse->getContent();
        $bodyEndTag = '</body';
        $bodyEndTagFound = strrpos($content, $bodyEndTag) !== false;

        if ($bodyEndTagFound) {
            //outer/edge - CookieYes handles its own auto-blocking (post-scan) so manual iframe rewriting is skipped
            if ($this->getCmpPlatform() !== null && $this->getCmpPlatform() !== CmpProvider::CMP_COOKIEYES) {
                $content = $this->applyIframeCookieRestriction($content, 'youtube');
                $content = $this->applyLiteYouTubeCookieRestriction($content);
            }
            $scripts = $this->extractScriptTags($content);
            if ($scripts) {
                $newBodyEndTagPosition = strrpos($content, $bodyEndTag);
                $content = substr_replace($content, $scripts . "\n", $newBodyEndTagPosition, 0);
                $httpResponse->setContent($content);
            }
        }

        return $result;
    }

    /**
     * Extracts and returns script tags found in given content.
     *
     * @param string $content
     */
    private function extractScriptTags(&$content): string
    {
        $scripts = '';
        $scriptOpen = '<script';
        $scriptClose = '</script>';
        $scriptOpenPos = strpos($content, $scriptOpen);

        while ($scriptOpenPos !== false) {
            $scriptClosePos = strpos($content, $scriptClose, $scriptOpenPos);
            $script = substr($content, $scriptOpenPos, $scriptClosePos - $scriptOpenPos + strlen($scriptClose));
            $isXMagentoTemplate = strpos($script, 'text/x-magento-template') !== false;

            if ($isXMagentoTemplate) {
                $scriptOpenPos = strpos($content, $scriptOpen, $scriptClosePos);
                continue;
            }

            //outer/edge skip Lazysizes & Cookiebot
            $skipScript = (
                str_contains($script, 'lazysizes')
                || str_contains($script, 'cookiebot')
                || str_contains($script, 'cookieyes')
                || str_contains($script, 'termly')
                || str_contains($script, 'data-head')
            );

            if ($skipScript) {
                $scriptOpenPos = strpos($content, $scriptOpen, $scriptClosePos);
                continue;
            }
            //outer/edge skip Lazysizes & Cookiebot & CookieYes

            $scripts .= "\n" . $script;
            $content = str_replace($script, '', $content);
            // Script cut out, continue search from its position.
            $scriptOpenPos = strpos($content, $scriptOpen, $scriptOpenPos);
        }

        return $scripts;
    }

    /**
     * Returns information whether moving JS to footer is enabled
     *
     * @return bool
     */
    private function isDeferEnabled(): bool
    {
        return $this->oeScopeConfig->isSetFlag(
            self::XML_PATH_DEV_MOVE_JS_TO_BOTTOM,
            ScopeInterface::SCOPE_STORE
        );
    }

    private function getCmpPlatform(): ?string
    {
        return $this->oeScopeConfig->getValue(
            self::XML_PATH_CMPPROVIDER,
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * outer/edge
     * https://support.cookiebot.com/hc/en-us/articles/360003790854-Iframe-cookie-consent-with-YouTube-example
     *
     * @param string $content
     */
    private function applyIframeCookieRestriction(&$content, $srcContains): string
    {
        $iframeOpen = '<iframe';
        $iframeClose = '</iframe>';
        $scriptRanges = $this->getScriptRanges($content);
        $iframeOpenPos = strpos($content, $iframeOpen);

        while ($iframeOpenPos !== false) {
            $scriptClosePos = strpos($content, $iframeClose, $iframeOpenPos);
            if ($scriptClosePos === false) {
                $scriptClosePos = strpos($content, '/>', $iframeOpenPos);
            }

            $iframe = substr($content, $iframeOpenPos, $scriptClosePos - $iframeOpenPos + strlen($iframeClose));

            if ($this->isWithinScript($iframeOpenPos, strlen($iframe), $scriptRanges)) {
                $iframeOpenPos = strpos($content, $iframeOpen, $iframeOpenPos + 1);
                continue;
            }

            $skipScript = (
                str_contains($iframe, $srcContains)
                || str_contains($iframe, 'data-cookieconsent')
                || str_contains($iframe, 'data-categories')
            );

            if ($skipScript) {
                $iframeOpenPos = strpos($content, $iframeOpen, $scriptClosePos + 1);
                continue;
            }

            $newIframe = $iframe;
            if ($this->getCmpPlatform() == CmpProvider::CMP_COOKIEBOT) {
                $newIframe = str_replace(' src=', ' data-cookieconsent="marketing" data-cookieblock-src=', $iframe);
            } elseif ($this->getCmpPlatform() == CmpProvider::CMP_TERMLY) {
                $newIframe = str_replace(' src=', ' data-categories="advertising" data-src=', $iframe);
            }

            $content = substr_replace($content, $newIframe, $iframeOpenPos, strlen($iframe));
            $scriptRanges = $this->getScriptRanges($content);
            $iframeOpenPos = strpos($content, $iframeOpen, $iframeOpenPos + strlen($newIframe));
        }

        return $content;
    }

    private function applyLiteYouTubeCookieRestriction(&$content): string
    {
        $elOpen = '<lite-youtube';
        $elClose = '</lite-youtube>';
        $scriptRanges = $this->getScriptRanges($content);
        $elOpenPos = strpos($content, $elOpen);

        while ($elOpenPos !== false) {
            $scriptClosePos = strpos($content, $elClose, $elOpenPos);
            $element = substr($content, $elOpenPos, $scriptClosePos - $elOpenPos + strlen($elClose));

            if ($this->isWithinScript($elOpenPos, strlen($element), $scriptRanges)) {
                $elOpenPos = strpos($content, $elOpen, $elOpenPos + 1);
                continue;
            }

            $skipScript = (str_contains($element, 'cookieconsent-optin-marketing') || str_contains($element, 'data-categories'));

            if ($skipScript) {
                $elOpenPos = strpos($content, $elOpen, $scriptClosePos);
                continue;
            }

            $newElement = $element;
            if ($this->getCmpPlatform() == CmpProvider::CMP_COOKIEBOT) {
                $newElement = str_replace('<lite-youtube', '<lite-youtube class="cookieconsent-optin-marketing"', $element);
            } elseif ($this->getCmpPlatform() == CmpProvider::CMP_TERMLY) {
                $newElement = str_replace('<lite-youtube', '<lite-youtube data-categories="advertising"', $element);
            }

            $content = substr_replace($content, $newElement, $elOpenPos, strlen($element));
            $scriptRanges = $this->getScriptRanges($content);
            $elOpenPos = strpos($content, $elOpen, $elOpenPos + strlen($newElement));
        }

        return $content;
    }

    /**
     * Returns start and end offsets of every script element in given content.
     *
     * @param string $content
     * @return array
     */
    private function getScriptRanges(string $content): array
    {
        $ranges = [];
        $scriptOpen = '<script';
        $scriptClose = '</script>';
        $scriptOpenPos = strpos($content, $scriptOpen);

        while ($scriptOpenPos !== false) {
            $scriptClosePos = strpos($content, $scriptClose, $scriptOpenPos);
            $scriptEndPos = $scriptClosePos === false
                ? strlen($content)
                : $scriptClosePos + strlen($scriptClose);
            $ranges[] = [$scriptOpenPos, $scriptEndPos];
            $scriptOpenPos = strpos($content, $scriptOpen, $scriptEndPos);
        }

        return $ranges;
    }

    /**
     * Returns whether the given content span overlaps any script element.
     *
     * @param int $start
     * @param int $length
     * @param array $scriptRanges
     * @return bool
     */
    private function isWithinScript(int $start, int $length, array $scriptRanges): bool
    {
        $end = $start + max($length, 1);

        foreach ($scriptRanges as [$scriptStart, $scriptEnd]) {
            if ($start < $scriptEnd && $end > $scriptStart) {
                return true;
            }
        }

        return false;
    }
}
