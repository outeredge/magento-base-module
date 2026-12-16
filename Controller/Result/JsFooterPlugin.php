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

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
        parent::__construct($this->scopeConfig);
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
            $provider = $this->getCmpPlatform();
            if ($provider === CmpProvider::CMP_COOKIEBOT || $provider === CmpProvider::CMP_TERMLY) {
                $content = $this->applyMediaCookieRestriction($content, $provider);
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
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_DEV_MOVE_JS_TO_BOTTOM,
            ScopeInterface::SCOPE_STORE
        );
    }

    private function getCmpPlatform(): ?string
    {
        return $this->scopeConfig->getValue(
            self::XML_PATH_CMPPROVIDER,
            ScopeInterface::SCOPE_STORE
        );
    }

    private function applyMediaCookieRestriction(string $content, string $provider): string
    {
        // Consume comments, quoted attributes and raw-text elements without rewriting their contents.
        // In particular, changing even one byte of an inline script invalidates its CSP hash.
        $tags = <<<'REGEX'
            ~<!--.*?(?:-->|\z)
            | <(?<raw>script|style|textarea|title|xmp|noembed|noframes|noscript|iframe)(?=[\s/>])
                (?<rawAttributes>(?:[^>"']++|"[^"]*"|'[^']*')*)>
                (?<rawText>(?:[^<]++|<(?!/\k<raw>\s*>))*+(?:</\k<raw>\s*>|\z))
            | <(?<tag>[a-z][\w:-]*)(?=[\s/>])(?<attributes>(?:[^>"']++|"[^"]*"|'[^']*')*)>
            ~isx
            REGEX;

        $cookiebot = $provider === CmpProvider::CMP_COOKIEBOT;
        return preg_replace_callback($tags, static function (array $match) use ($cookiebot): string {
            if (strtolower($match['raw'] ?? '') === 'iframe') {
                $attributes = $match['rawAttributes'];
                if (preg_match('~\b(?:youtube|data-cookieconsent|data-categories)\b~i', $attributes)) {
                    return $match[0];
                }

                $source = $cookiebot
                    ? 'data-cookieconsent="marketing" data-cookieblock-src'
                    : 'data-categories="advertising" data-src';
                $attributes = preg_replace(
                    '~(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|(\s)src(?=\s*=)~i',
                    '$1' . $source,
                    $attributes,
                    1
                ) ?? $attributes;

                return '<' . $match['raw'] . $attributes . '>' . $match['rawText'];
            }

            if (strtolower($match['tag'] ?? '') === 'lite-youtube'
                && !preg_match('~\b(?:cookieconsent-optin-marketing|data-categories)\b~i', $match['attributes'])) {
                $consent = $cookiebot ? 'class="cookieconsent-optin-marketing"' : 'data-categories="advertising"';
                return '<' . $match['tag'] . ' ' . $consent . $match['attributes'] . '>';
            }

            return $match[0];
        }, $content) ?? $content;
    }
}
