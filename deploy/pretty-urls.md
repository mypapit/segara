# Deploy Segara with pretty URLs

Use this runbook to configure page URLs and live public indexes on a new or existing Segara deployment.

## Choose the page URL style

1. Set the canonical HTTPS origin and the public mount path in `settings/config.php`. Keep `base_path` empty for a site at the domain root. For a site mounted at `https://example.com/segara/`, set `base_url` to `https://example.com` and `base_path` to `/segara`.
2. Set `'pretty_urls' => true` to generate links such as `/about`. This is the default for existing configs. Set it to `false` to generate `/index.php?page=about` links. Each style adds the configured mount path and is used for generated page links, canonical tags, feeds and indexes.
3. Point the web server at the deployed `public/` or `public_html/` directory. Keep the database, settings and uploads outside the document root.

## nginx and PHP-FPM

Start from [nginx-php-fpm.conf](nginx-php-fpm.conf). Set the server name, certificate paths, document root and PHP-FPM socket. Keep the existing access restrictions for private data and the PHP handler. It must forward the original request URI with `fastcgi_param REQUEST_URI $request_uri;`, which the standard `fastcgi_params` file supplies.

These two blocks belong inside the site’s `server` block.

```nginx
location ~ ^/(?:robots\.txt|sitemap\.xml|llms\.txt|rss\.xml)$ {
    rewrite ^ /index.php last;
}

location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

For a site mounted under `/segara/` where nginx already maps that prefix to the public directory, match `^/segara/(?:robots\.txt|sitemap\.xml|llms\.txt|rss\.xml)$` and rewrite to `/segara/index.php`. Scope the fallback to `location /segara/` and use `/segara/index.php?$query_string` as its final argument. The PHP handler must resolve `/segara/index.php` to the deployed front controller.

With `pretty_urls = false`, the sample still accepts existing pretty links. If the site should accept query-style links only, use `try_files $uri $uri/ =404;` in that site’s fallback location and keep the public index block. Validate and reload with `sudo nginx -t && sudo systemctl reload nginx`.

## Apache and shared hosting

Use [apache-vhost.conf](apache-vhost.conf) on a managed server, or deploy [public/.htaccess](../public/.htaccess) into the actual document root on shared hosting. Enable Apache 2.4’s `mod_rewrite`, set `DirectoryIndex index.php`, and keep `FollowSymLinks` or `SymLinksIfOwnerMatch` enabled in the relevant `<Directory>`. For the supplied `.htaccess`, allow `FileInfo`, `AuthConfig`, and `Options=Indexes,MultiViews` overrides, or use `AllowOverride All` in that directory. The sample disables `MultiViews` so page slugs reach Segara.

The sample routes the public indexes before checking real files. Its relative `index.php` target works in the normal document root and in a subdirectory. If Apache maps a mount through an alias and resolves the target incorrectly, add `RewriteBase /segara/` just below `RewriteEngine On` and use the actual mount path.

If `mod_rewrite` is unavailable, set `pretty_urls` to `false` for public pages. Ask the host for a front-controller mapping for the public indexes, or use `FallbackResource /index.php` when `mod_dir` and the host’s `Indexes` overrides are available. For a subdirectory, use `FallbackResource /segara/index.php`. With `FallbackResource`, move the old generated metadata files out of the document root so the fallback can run. A server with no way to route the public index paths to PHP can only serve static exports.

Run `apache2ctl configtest` before reloading Apache if you manage the server.

## Upgrade and verify

1. Deploy the updated routing rules with the PHP code. If the site has generated `robots.txt`, `sitemap.xml`, or `llms.txt` files in its document root, move those exports outside the document root after confirming the routes. Remove any CDN or reverse-proxy rule that serves or caches an old copy and purge any cached responses for those three URLs.
2. Request both URL forms for a known published page. In pretty mode, both should return the page and its canonical link should use the pretty URL. In query mode, the query URL and its canonical link should use `index.php?page=slug`. A nonexistent slug should return HTTP 404.
3. Fetch the public indexes as an anonymous client. The sitemap and `llms.txt` should return HTTP 200 with `Cache-Control: no-store` and list the selected canonical URL. `robots.txt` should return HTTP 200 and declare the sitemap without listing any private paths.
4. Publish or edit a test page, then refetch both indexes without running a rebuild command. Check the new slug or title and description as applicable, and then verify the page disappears from both indexes when unpublished. Run this check on a staging site or with a page set aside for deployment checks.

```sh
SITE=https://example.com
SLUG=about
curl -fsS "$SITE/$SLUG" | grep 'rel="canonical"'
curl -fsS "$SITE/index.php?page=$SLUG" | grep 'rel="canonical"'
curl -fsSi "$SITE/sitemap.xml"
curl -fsSi "$SITE/llms.txt"
curl -fsS "$SITE/robots.txt"
```

Append the mount path to `SITE` for a subdirectory deployment. Crawlers look for `/robots.txt` at the origin root. Add the mounted sitemap URL to the host’s root robots file and preserve any existing directives for other sites at that origin.

Use `php bin/rebuild-public-files --public=/path/to/export` when you need static snapshots. Live requests read the current database and require no write access to the document root.
