<?php

declare(strict_types=1);

use Segara\Config;
use Segara\Contact\{ContactController, MessageRepository};
use Segara\Feeds\RssController;
use Segara\Maintenance\PublicFiles;
use Segara\Blocks\{BlockRenderer, BlockRepository, PublicBlocks};
use Segara\Menus\MenuRepository;
use Segara\Media\MediaRepository;
use Segara\Storage\Database;
use Segara\Pages\PageRepository;
use Segara\Settings\SettingsRepository;
use Segara\Auth\{Session,Csrf,PageAccess};
use Segara\View\{Links,Renderer};
use Segara\Http\{Request,Response};
use Segara\Http\ErrorHandler;
use Segara\Support\Logger;
use Segara\PublicSite\{PageController,HomeController};

require dirname(__DIR__) . '/vendor/autoload.php';
$data = getenv('SEGARA_DATA') ?: dirname(__DIR__);
$config = Config::load($data . '/settings/config.php');
(new ErrorHandler(new Logger($data . '/store/logs'), $config))->register();
$pdo = Database::connect($data . '/store/segara.sqlite');
$pages = new PageRepository($pdo);
$request = Request::fromGlobals();
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$prefix = $config->basePath;
$route = is_string($path) && ($path === $prefix || str_starts_with($path, $prefix . '/'))
    ? substr($path, strlen($prefix))
    : null;

if ($route !== null) {
    $metadata = (new PublicFiles($config, $pages))->response(substr($route, 1));
    if ($metadata !== null) {
        if ($request->isMutation()) {
            (new Response(405, ['Allow' => 'GET, HEAD']))->send();
        } else {
            (new Response($metadata->status(), $metadata->headers(), $request->method() === 'HEAD' ? '' : $metadata->body()))->send();
        }
        return;
    }
}

$session = new Session($config, $data . '/store/sessions');
$csrf = new Csrf($session);
$renderer = new Renderer($config, null, new SettingsRepository($pdo));
$blocks = new PublicBlocks(new BlockRepository($pdo), new BlockRenderer($config, new MenuRepository($pdo), new MediaRepository($pdo)));
$menus = new MenuRepository($pdo);
$links = new Links($config);
$settingsRepository = new SettingsRepository($pdo);
$primaryMenuId = $settingsRepository->get('primary_menu_id');
if ($primaryMenuId === null) {
    $menuList = $menus->listMenus();
    $primaryMenuId = $menuList[0]['id'] ?? null;
}
$navigation = is_string($primaryMenuId) ? $menus->navigation($primaryMenuId, $links) : [];
if ($navigation === []) {
    // The stored menu may have been deleted; fall back to the oldest one.
    $menuList = $menus->listMenus();
    $navigation = $menuList === [] ? [] : $menus->navigation($menuList[0]['id'], $links);
}
$contact = new ContactController(new MessageRepository($pdo), $session, $csrf, $pdo);
$controller = new PageController($pages, new PageAccess($pdo,$session,$csrf), $renderer, $csrf, $contact, $blocks, $navigation);
$home = new HomeController($config, $pages, $renderer, $blocks, $navigation);
$rss = new RssController($config, $pages, new MediaRepository($pdo));
$page = $request->query('page');
if (in_array($route, ['', '/', '/index.php'], true)) {
    $response = match (true) {
        is_string($page) => $controller->show($page, $request),
        $page === null => $home->index(),
        default => $controller->notFound(),
    };
} elseif ($route === '/rss.xml') {
    $response = $rss->feed();
} elseif ($route !== null && preg_match('#\A/([a-z0-9]+(?:-[a-z0-9]+)*)/?\z#', $route, $match) === 1) {
    $response = $controller->show($match[1], $request);
} else {
    $response = $controller->notFound();
}

(new Response($response->status(), $response->headers(), $request->method() === 'HEAD' ? '' : $response->body()))->send();
