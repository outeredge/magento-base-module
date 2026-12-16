<?php

declare(strict_types=1);

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Layout;
use OuterEdge\Base\Controller\Result\JsFooterPlugin;
use OuterEdge\Base\Model\Config\Source\CmpProvider;

// Run with the Magento installation's Composer autoloader as the first argument.
require_once $argv[1] ?? throw new InvalidArgumentException('Pass the path to Magento vendor/autoload.php.');

$videoScript = <<<'HTML'
    <script>
    const video = `<iframe src="https://player.vimeo.com/video/1"></iframe>`;
    const preview = `<lite-youtube videoid="abc"></lite-youtube>`;
    </script>
    HTML;
$headScript = <<<'HTML'
    <script data-head>
    const headVideo = `<iframe src="https://player.vimeo.com/video/2"></iframe>`;
    </script>
    HTML;
$comment = '<!-- <iframe src="ignored"></iframe> -->';
$text = '<textarea><lite-youtube videoid="ignored"></lite-youtube></textarea>';
$quotedAttribute = '<div data-template=\'<iframe src="ignored"></iframe>\'></div>';
$vimeo = '<iframe title="video > preview; src=ignored" src="https://player.vimeo.com/video/1"></iframe>';
$youtube = '<iframe src="https://www.youtube-nocookie.com/embed/abc"></iframe>';
$liteYoutube = '<lite-youtube videoid="abc"></lite-youtube>';
$existingConsent = '<iframe data-categories="advertising" data-src="https://example.com"></iframe>';
$page = '<html><head>' . $headScript . '</head><body>' . $videoScript . $comment . $text . $quotedAttribute
    . $vimeo . $youtube . $liteYoutube . $existingConsent . '</body></html>';

$cases = [
    CmpProvider::CMP_TERMLY => ['data-categories="advertising" data-src=', 'data-categories="advertising"'],
    CmpProvider::CMP_COOKIEBOT => ['data-cookieconsent="marketing" data-cookieblock-src=',
        'class="cookieconsent-optin-marketing"'],
    CmpProvider::CMP_COOKIEYES => ['src=', ''],
];

foreach ($cases as $provider => [$source, $liteConsent]) {
    $config = new class ($provider) implements ScopeConfigInterface {
        public function __construct(private readonly string $provider)
        {
        }

        public function getValue($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null): string
        {
            return $this->provider;
        }

        public function isSetFlag($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null): bool
        {
            return true;
        }
    };
    $response = new class ($page) implements ResponseInterface {
        public function __construct(private string $content)
        {
        }

        public function getContent(): string
        {
            return $this->content;
        }

        public function setContent(string $content): void
        {
            $this->content = $content;
        }

        public function sendResponse(): void
        {
        }
    };

    $layout = (new ReflectionClass(Layout::class))->newInstanceWithoutConstructor();
    (new JsFooterPlugin($config))->afterRenderResult($layout, $layout, $response);

    $expectedVimeo = str_replace('src="https://', $source . '"https://', $vimeo);
    $expectedLiteYoutube = $liteConsent === '' ? $liteYoutube :
        str_replace('<lite-youtube ', '<lite-youtube ' . $liteConsent . ' ', $liteYoutube);
    $expected = '<html><head>' . $headScript . '</head><body>' . $comment . $text . $quotedAttribute
        . $expectedVimeo . $youtube . $expectedLiteYoutube . $existingConsent
        . "\n" . $videoScript . "\n</body></html>";
    if ($expected !== $response->getContent()) {
        throw new RuntimeException('Unexpected media or inline script changes for ' . $provider);
    }
}
