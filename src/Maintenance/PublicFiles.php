<?php

declare(strict_types=1);

namespace Segara\Maintenance;

use RuntimeException;
use Segara\Config;
use Segara\Feeds\Xml;
use Segara\Http\Response;
use Segara\Pages\PageRepository;
use Segara\View\Links;

/**
 * Serve public metadata from the current published pages and export static copies on demand.
 */
final class PublicFiles
{
    private readonly Links $links;

    public function __construct(
        Config $config,
        private readonly PageRepository $pages,
        private readonly ?string $publicRoot = null,
    ) {
        $this->links = new Links($config);
    }

    public function response(string $name): ?Response
    {
        $body = match ($name) {
            'robots.txt' => $this->robots(),
            'sitemap.xml' => $this->sitemap($this->publishedEntries()),
            'llms.txt' => $this->llms($this->publishedEntries()),
            default => null,
        };
        if ($body === null) {
            return null;
        }

        return new Response(200, [
            'Content-Type' => $name === 'sitemap.xml' ? 'application/xml; charset=UTF-8' : 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $body);
    }

    /** @return list<string> */
    public function rebuild(): array
    {
        $entries = $this->publishedEntries();
        $this->atomicWrite('sitemap.xml', $this->sitemap($entries));
        $this->atomicWrite('robots.txt', $this->robots());
        $this->atomicWrite('llms.txt', $this->llms($entries));

        return ['sitemap.xml', 'robots.txt', 'llms.txt'];
    }

    /**
     * @return list<array{url: string, lastmod: string, title: string, description: string}>
     */
    private function publishedEntries(): array
    {
        $entries = [];
        foreach ($this->pages->listPublishedIndex() as $page) {
            $entries[] = [
                'url' => $this->links->pageUrl($page['slug']),
                'lastmod' => $page['updated_at'],
                'title' => $page['title'],
                'description' => $page['description'],
            ];
        }

        return $entries;
    }

    /**
     * @param list<array{url: string, lastmod: string, title: string, description: string}> $entries
     */
    private function sitemap(array $entries): string
    {
        $xml = new Xml();
        $xml->stylesheet('sitemap-styles.xml');
        $xml->start('urlset')->attribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xml->start('url');
        $xml->element('loc', $this->links->url());
        $xml->end();
        foreach ($entries as $entry) {
            $xml->start('url');
            $xml->element('loc', $entry['url']);
            $timestamp = strtotime($entry['lastmod']);
            if ($timestamp !== false) {
                $xml->element('lastmod', gmdate('Y-m-d\TH:i:s\Z', $timestamp));
            }
            $xml->end();
        }
        $xml->end();

        return $xml->toString();
    }

    private function robots(): string
    {
        return "User-agent: *\n\nSitemap: " . $this->links->url('/sitemap.xml') . "\n";
    }

    /**
     * @param list<array{url: string, lastmod: string, title: string, description: string}> $entries
     */
    private function llms(array $entries): string
    {
        $lines = [
            '# Segara',
            '',
            '> Latest published pages.',
            '',
            '- [Home](' . $this->links->url() . ')',
        ];
        foreach ($entries as $entry) {
            $description = trim($entry['description']);
            $suffix = $description === '' ? '' : ': ' . $description;
            $lines[] = '- [' . $this->linkText($entry['title']) . '](' . $entry['url'] . ')' . $suffix;
        }

        return implode("\n", $lines) . "\n";
    }

    private function linkText(string $title): string
    {
        return str_replace(['[', ']'], ['\\[', '\\]'], $title);
    }

    private function atomicWrite(string $name, string $content): void
    {
        if ($this->publicRoot === null) {
            throw new RuntimeException('A destination directory is required to export public files.');
        }
        $path = rtrim($this->publicRoot, '/') . '/' . $name;
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new RuntimeException("Could not write {$name}.");
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Could not atomically replace {$name}.");
        }
    }
}
