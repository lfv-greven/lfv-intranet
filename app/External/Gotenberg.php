<?php

namespace App\External;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class Gotenberg
{
    public function __construct(
        private readonly ?string $url,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
    ) {}

    /** @param array<string, string> $assets File names mapped to their contents. */
    public function htmlToPdf(string $html, array $assets = []): string
    {
        if (blank($html)) {
            throw new InvalidArgumentException('PDF HTML must not be empty.');
        }

        foreach ($assets as $name => $contents) {
            if (! is_string($name) || basename($name) !== $name || str_contains($name, '\\')
                || in_array($name, ['index.html', '.', '..'], true) || ! is_string($contents) || $contents === '') {
                throw new InvalidArgumentException('PDF assets require unique, bare file names and non-empty contents.');
            }
        }

        return $this->pdf('forms/chromium/convert/html', ['index.html' => $html, ...$assets], [
            'paperSize' => 'A4',
            'preferCssPageSize' => 'true',
            'printBackground' => 'true',
            'nativeTaggedPdf' => 'true',
            'failOnResourceLoadingFailed' => 'true',
            'failOnResourceHttpStatusCodes' => '[499,599]',
        ]);
    }

    /** @param list<string> $files PDF contents in the required page order. */
    public function merge(array $files): string
    {
        if (count($files) < 2) {
            throw new InvalidArgumentException('Merging requires at least two PDFs.');
        }

        $uploads = [];

        foreach (array_values($files) as $index => $file) {
            if (! is_string($file) || ! str_starts_with($file, '%PDF-')) {
                throw new InvalidArgumentException('Merge inputs must be PDFs.');
            }

            $uploads[sprintf('%08d.pdf', $index)] = $file;
        }

        return $this->pdf('forms/pdf/merge', $uploads);
    }

    private function pdf(string $route, array $files, array $fields = []): string
    {
        if (blank($this->url) || ! filter_var($this->url, FILTER_VALIDATE_URL)
            || ! in_array(parse_url($this->url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new RuntimeException('Configure a valid GOTENBERG_URL.');
        }

        if (filled($this->username) !== filled($this->password)) {
            throw new RuntimeException('Configure both Gotenberg Basic Auth credentials or neither.');
        }

        $trace = (string) Str::uuid();
        $request = Http::baseUrl($this->url)
            ->connectTimeout(5)
            ->timeout(40)
            ->withoutRedirecting()
            ->withHeaders(['Accept' => 'application/pdf', 'Gotenberg-Trace' => $trace]);

        if (filled($this->username)) {
            $request->withBasicAuth($this->username, $this->password);
        }

        foreach ($files as $name => $contents) {
            $request->attach('files', $contents, $name);
        }

        try {
            $response = $request->post($route, $fields);
        } catch (ConnectionException) {
            throw new RuntimeException("Gotenberg connection failed; trace={$trace}.");
        }

        // Error bodies may contain document data; use the trace to diagnose them on the server.
        if (! $response->ok()) {
            throw new RuntimeException("Gotenberg returned HTTP {$response->status()}; trace={$trace}.");
        }

        $pdf = $response->body();

        if (Str::lower(trim(Str::before($response->header('Content-Type'), ';'))) !== 'application/pdf'
            || ! str_starts_with($pdf, '%PDF-') || ! str_ends_with(rtrim($pdf), '%%EOF')) {
            throw new RuntimeException("Gotenberg returned an invalid PDF response; trace={$trace}.");
        }

        return $pdf;
    }
}
