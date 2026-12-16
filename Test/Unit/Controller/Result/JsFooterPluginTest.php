<?php
declare(strict_types=1);

namespace OuterEdge\Base\Test\Unit\Controller\Result;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Response\Http;
use Magento\Framework\View\Result\Layout;
use OuterEdge\Base\Controller\Result\JsFooterPlugin;
use OuterEdge\Base\Model\Config\Source\CmpProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class JsFooterPluginTest extends TestCase
{
    private const INLINE_SCRIPT = <<<'HTML'
<script>
function initGallery() {
    return {
        getVimeoVideo(videoId, timestamp) {
            return `<iframe id="${'vimeo' + videoId + timestamp}"
                src="https://player.vimeo.com/video/1"
                allow="autoplay; fullscreen"></iframe>`;
        },
        getYoutubeVideo() {
            return '<lite-youtube src="https://www.youtube.com/embed/abc"></lite-youtube>';
        }
    };
}
</script>
HTML;

    private const REAL_IFRAME = '<iframe src="https://player.vimeo.com/video/2" allow="autoplay"></iframe>';

    private const REAL_LITE_YOUTUBE = '<lite-youtube src="https://www.youtube.com/embed/xyz"></lite-youtube>';

    /**
     * @var ScopeConfigInterface|MockObject
     */
    private $scopeConfig;

    /**
     * @var Http|MockObject
     */
    private $response;

    /**
     * @var string
     */
    private $content = '';

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->response = $this->createMock(Http::class);
        $this->response->method('getContent')->willReturnCallback(fn () => $this->content);
        $this->response->method('setContent')->willReturnCallback(function ($value) {
            $this->content = $value;
            return $this->response;
        });
    }

    public function testTermlyLeavesInlineScriptUntouchedAndGatesRealIframe(): void
    {
        $output = $this->render(CmpProvider::CMP_TERMLY, $this->getFixture());

        $this->assertStringContainsString(self::INLINE_SCRIPT, $output);
        $this->assertStringContainsString(
            '<iframe data-categories="advertising" data-src="https://player.vimeo.com/video/2"',
            $output
        );
        $this->assertStringNotContainsString(self::REAL_IFRAME, $output);
        $this->assertScriptMovedBeforeBodyEnd($output);
    }

    public function testCookiebotLeavesInlineScriptUntouchedAndGatesRealIframe(): void
    {
        $output = $this->render(CmpProvider::CMP_COOKIEBOT, $this->getFixture());

        $this->assertStringContainsString(self::INLINE_SCRIPT, $output);
        $this->assertStringContainsString(
            '<iframe data-cookieconsent="marketing" data-cookieblock-src="https://player.vimeo.com/video/2"',
            $output
        );
        $this->assertStringNotContainsString(self::REAL_IFRAME, $output);
        $this->assertScriptMovedBeforeBodyEnd($output);
    }

    public function testCookieYesDoesNotRewriteAnything(): void
    {
        $output = $this->render(CmpProvider::CMP_COOKIEYES, $this->getFixture());

        $this->assertStringContainsString(self::INLINE_SCRIPT, $output);
        $this->assertStringContainsString(self::REAL_IFRAME, $output);
        $this->assertStringContainsString(self::REAL_LITE_YOUTUBE, $output);
        $this->assertStringNotContainsString('data-categories', $output);
        $this->assertStringNotContainsString('data-cookieconsent', $output);
        $this->assertStringNotContainsString('cookieconsent-optin-marketing', $output);
        $this->assertScriptMovedBeforeBodyEnd($output);
    }

    /**
     * @dataProvider emptyProviderDataProvider
     */
    public function testEmptyProviderNeitherRewritesNorDeletesRealEmbeds(?string $provider): void
    {
        $output = $this->render($provider, $this->getFixture());

        $this->assertStringContainsString(self::INLINE_SCRIPT, $output);
        $this->assertStringContainsString(self::REAL_IFRAME, $output);
        $this->assertStringContainsString(self::REAL_LITE_YOUTUBE, $output);
        $this->assertScriptMovedBeforeBodyEnd($output);
    }

    public function emptyProviderDataProvider(): array
    {
        return [
            'null' => [null],
            'none' => [''],
            'unknown' => ['other'],
        ];
    }

    /**
     * @dataProvider liteYouTubeDataProvider
     */
    public function testLiteYouTubeTaggedOutsideScriptOnly(string $provider, string $expected): void
    {
        $output = $this->render($provider, $this->getFixture());

        $this->assertStringContainsString(self::INLINE_SCRIPT, $output);
        $this->assertStringContainsString($expected . ' src="https://www.youtube.com/embed/xyz"', $output);
        $this->assertStringNotContainsString(self::REAL_LITE_YOUTUBE, $output);
        $this->assertSame(1, substr_count($output, $expected));
    }

    public function liteYouTubeDataProvider(): array
    {
        return [
            'termly' => [CmpProvider::CMP_TERMLY, '<lite-youtube data-categories="advertising"'],
            'cookiebot' => [CmpProvider::CMP_COOKIEBOT, '<lite-youtube class="cookieconsent-optin-marketing"'],
        ];
    }

    public function testIdenticalIframeInsideScriptIsNotRewritten(): void
    {
        $script = '<script>const tpl = \'' . self::REAL_IFRAME . '\';</script>';
        $html = '<html><body>' . self::REAL_IFRAME . $script . self::REAL_IFRAME . '</body></html>';

        $output = $this->render(CmpProvider::CMP_TERMLY, $html);

        $this->assertStringContainsString($script, $output);
        $this->assertSame(
            2,
            substr_count($output, '<iframe data-categories="advertising" data-src="https://player.vimeo.com/video/2"')
        );
    }

    public function testMultipleRealEmbedsAreAllGated(): void
    {
        $html = '<html><body>'
            . self::REAL_LITE_YOUTUBE
            . self::INLINE_SCRIPT
            . '<lite-youtube src="https://www.youtube.com/embed/second"></lite-youtube>'
            . '<iframe src="https://player.vimeo.com/video/3"></iframe>'
            . '</body></html>';

        $output = $this->render(CmpProvider::CMP_TERMLY, $html);

        $this->assertStringContainsString(self::INLINE_SCRIPT, $output);
        $this->assertSame(2, substr_count($output, '<lite-youtube data-categories="advertising"'));
        $this->assertStringContainsString(
            '<iframe data-categories="advertising" data-src="https://player.vimeo.com/video/3"',
            $output
        );
    }

    public function testYoutubeIframeIsSkipped(): void
    {
        $iframe = '<iframe src="https://www.youtube.com/embed/abc"></iframe>';
        $html = '<html><body>' . $iframe . '<script>var a = 1;</script></body></html>';

        $output = $this->render(CmpProvider::CMP_TERMLY, $html);

        $this->assertStringContainsString($iframe, $output);
    }

    public function testNothingChangesWhenMoveScriptToBottomDisabled(): void
    {
        $html = $this->getFixture();

        $output = $this->render(CmpProvider::CMP_TERMLY, $html, false);

        $this->assertSame($html, $output);
    }

    private function render(?string $provider, string $html, bool $deferEnabled = true): string
    {
        $this->content = $html;
        $this->scopeConfig->method('isSetFlag')
            ->with('dev/js/move_script_to_bottom')
            ->willReturn($deferEnabled);
        $this->scopeConfig->method('getValue')
            ->with(JsFooterPlugin::XML_PATH_CMPPROVIDER)
            ->willReturn($provider);

        $layout = $this->createMock(Layout::class);
        $plugin = new JsFooterPlugin($this->scopeConfig);
        $plugin->afterRenderResult($layout, $layout, $this->response);

        return $this->content;
    }

    private function getFixture(): string
    {
        return '<html><head><title>Test</title></head><body>'
            . '<div class="gallery">' . self::INLINE_SCRIPT . '</div>'
            . '<div class="description">' . self::REAL_IFRAME . '</div>'
            . '<div class="video">' . self::REAL_LITE_YOUTUBE . '</div>'
            . '<footer>Footer</footer>'
            . '</body></html>';
    }

    private function assertScriptMovedBeforeBodyEnd(string $output): void
    {
        $this->assertStringContainsString('<div class="gallery"></div>', $output);
        $this->assertStringEndsWith("\n" . self::INLINE_SCRIPT . "\n</body></html>", $output);
    }
}
