<?php

namespace Tests\Feature;

use App\External\Gotenberg;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GotenbergTest extends TestCase
{
    private const PDF = "%PDF-1.7\nTest PDF\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_html_uses_native_options_assets_and_optional_authentication(): void
    {
        Http::fake(['*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);
        $client = new Gotenberg('http://gotenberg.test', 'user', 'secret');

        $this->assertSame(self::PDF, $client->htmlToPdf('<h1>Test</h1>', ['logo.svg' => '<svg/>']));
        Http::assertSent(fn (Request $request) => $request->url() === 'http://gotenberg.test/forms/chromium/convert/html'
            && $request->hasFile('files', '<h1>Test</h1>', 'index.html')
            && $request->hasFile('files', '<svg/>', 'logo.svg')
            && collect($request->data())->firstWhere('name', 'paperSize')['contents'] === 'A4'
            && collect($request->data())->firstWhere('name', 'nativeTaggedPdf')['contents'] === 'true'
            && collect($request->data())->firstWhere('name', 'preferCssPageSize')['contents'] === 'true'
            && collect($request->data())->firstWhere('name', 'failOnResourceLoadingFailed')['contents'] === 'true'
            && collect($request->data())->firstWhere('name', 'failOnResourceHttpStatusCodes')['contents'] === '[499,599]'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('user:secret'))
            && $request->hasHeader('Gotenberg-Trace'));
    }

    public function test_merge_preserves_order_even_with_more_than_ten_files(): void
    {
        Http::fake(['*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf; charset=binary'])]);
        $files = array_map(fn ($i) => "%PDF-1.7\nPage {$i}\n%%EOF", range(0, 11));

        $this->assertSame(self::PDF, (new Gotenberg('http://gotenberg.test'))->merge($files));
        Http::assertSent(function (Request $request) use ($files) {
            $this->assertSame('http://gotenberg.test/forms/pdf/merge', $request->url());
            $this->assertFalse($request->hasHeader('Authorization'));
            foreach ($files as $i => $file) {
                $this->assertTrue($request->hasFile('files', $file, sprintf('%08d.pdf', $i)));
            }

            return true;
        });
    }

    #[DataProvider('invalidResponses')]
    public function test_rejects_errors_and_invalid_pdf_responses(int $status, string $type, string $body): void
    {
        Http::fake(['*' => Http::response($body, $status, ['Content-Type' => $type])]);

        try {
            (new Gotenberg('http://gotenberg.test'))->htmlToPdf('<h1>Test</h1>');
            $this->fail('Invalid response was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('trace=', $exception->getMessage());
            $this->assertStringNotContainsString('PRIVATE DATA', $exception->getMessage());
            Http::assertSentCount(1);
        }
    }

    public static function invalidResponses(): array
    {
        return [
            'old endpoint' => [404, 'text/plain', 'PRIVATE DATA'],
            'invalid document' => [400, 'text/plain', 'PRIVATE DATA'],
            'credentials' => [401, 'text/plain', 'PRIVATE DATA'],
            'overload' => [429, 'text/plain', 'PRIVATE DATA'],
            'timeout' => [503, 'text/plain', 'PRIVATE DATA'],
            'redirect' => [302, 'text/html', 'PRIVATE DATA'],
            'accepted webhook' => [204, 'application/pdf', ''],
            'html success' => [200, 'text/html', 'PRIVATE DATA'],
            'zip success' => [200, 'application/zip', 'PK'],
            'empty pdf' => [200, 'application/pdf', ''],
            'truncated pdf' => [200, 'application/pdf', '%PDF-1.7 PRIVATE DATA'],
        ];
    }

    public function test_connection_failure_does_not_expose_credentials(): void
    {
        Http::fake(['*' => Http::failedConnection('PRIVATE DATA')]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Gotenberg connection failed; trace=');
        (new Gotenberg('http://gotenberg.test'))->htmlToPdf('<p>Test</p>');
    }

    public function test_rejects_reserved_asset_names_before_sending(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Gotenberg('http://gotenberg.test'))->htmlToPdf('<p>Test</p>', ['index.html' => 'replacement']);
    }

    public function test_rejects_non_pdf_merge_inputs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Gotenberg('http://gotenberg.test'))->merge([self::PDF, 'error']);
    }

    public function test_requires_complete_credentials(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('both Gotenberg Basic Auth credentials');
        (new Gotenberg('http://gotenberg.test', 'user'))->htmlToPdf('<p>Test</p>');
    }
}
