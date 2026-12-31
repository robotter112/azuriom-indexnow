<?php

/*
 * What IndexNow reports, in a real Azuriom with a second plugin that knows nothing
 * about IndexNow (tests/stubs/indexnow-demo). Run from the root of a fresh Azuriom
 * with both plugins enabled (see ci.sh); the IndexNow endpoint is faked.
 */

use Azuriom\Models\Page;
use Azuriom\Models\Post;
use Azuriom\Models\Setting;
use Azuriom\Models\User;
use Azuriom\Plugin\Indexnow\Client;
use Azuriom\Plugin\Indexnow\Reporter;
use Azuriom\Plugin\Indexnow\SiteUrls;
use Azuriom\Plugin\Indexnow\UrlSource;
use Azuriom\Plugin\IndexnowDemo\Models\Item;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An uncaught error must fail the run.
set_exception_handler(function (Throwable $e): never {
    echo 'FAIL  uncaught '.$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')'.PHP_EOL;
    exit(1);
});

$label = getenv('INDEXNOW_AZBOOST') ? ' [AzBoost]' : '';
$failures = 0;

function check(bool $ok, string $label): void
{
    global $failures;

    echo ($ok ? 'ok    ' : 'FAIL  ').$label.PHP_EOL;
    $failures += $ok ? 0 : 1;
}

// The IndexNow endpoint answers $status. The site itself answers what $site says
// for an address (200 when not listed, 'down' when it cannot be reached): that is
// what a visitor who is not logged in gets.
$status = 200;
$location = null; // where the endpoint sends the report on to
$site = [];
Http::fake(function ($request) use (&$status, &$site, &$location) {
    if (str_ends_with($request->url(), '/redirected.txt')) {
        return Http::response('', 302, ['Location' => url('/abcdef12.txt')]);
    }

    // Oversized answers for the size limits.
    $loc = '<url><loc>http://localhost/x</loc></url></urlset>';
    $fixed = [
        url('/big-key.txt') => fn () => str_repeat('a', 4096),
        url('/big-sitemap.xml') => fn () => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.str_repeat(' ', UrlSource::MAX_BYTES).$loc,
        url('/small-sitemap.xml') => fn () => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$loc,
    ];

    if (isset($fixed[$request->url()])) {
        return Http::response($fixed[$request->url()](), 200);
    }

    if (str_starts_with($request->url(), url('/'))) {
        $file = public_path(basename((string) parse_url($request->url(), PHP_URL_PATH)));

        if (str_ends_with($request->url(), '.txt') && is_file($file)) {
            return Http::response(file_get_contents($file), 200);
        }

        $answer = $site[$request->url()] ?? 200;

        if ($answer === 'down') {
            throw new Illuminate\Http\Client\ConnectionException('The site cannot reach itself');
        }

        return Http::response('', $answer);
    }

    return Http::response('', $status, $location !== null && $request->method() === 'POST' ? ['Location' => $location] : []);
});

// What one request reports: the lists sent to IndexNow when it ends.
$seen = 0;
$reported = function () use ($app, &$seen): array {
    $app->terminate();
    $requests = Http::recorded()->slice($seen)->values();
    $seen += $requests->count();

    return $requests->filter(fn ($pair) => $pair[0]->method() === 'POST')->map(fn ($pair) => $pair[0]->data()['urlList'] ?? [])->values()->all();
};

Cache::flush();
Setting::updateSettings(['indexnow.key' => Client::generateKey(), 'indexnow.auto' => '1']);
$reported();

$author = User::forceCreate(['name' => 'IndexNow'.uniqid(), 'email' => uniqid().'@example.test', 'password' => 'secret-'.uniqid()]);
$post = fn (string $slug, string $when = '-1 day') => Post::forceCreate([
    'author_id' => $author->id, 'title' => $slug, 'slug' => $slug, 'description' => $slug, 'content' => "<p>$slug</p>", 'published_at' => now()->modify($when),
]);

// --- pages and posts ---------------------------------------------------------

$one = $post('first-post');
check($reported() === [[route('posts.show', 'first-post'), route('posts.index'), Client::siteRoot().'/']], 'a published post is reported when saved, with the pages that list it'.$label);

$two = $post('second-post');
$three = $post('third-post');
check($reported() === [[route('posts.show', 'second-post'), route('posts.show', 'third-post')]], 'what changes in one request goes out as one report');
check(Azuriom\Plugin\Indexnow\Client::last()['count'] === 2 && Azuriom\Plugin\Indexnow\Client::last()['ok'] && Azuriom\Plugin\Indexnow\Client::today() >= 3, 'the admin page knows the last report and the addresses of today');

$draft = $post('draft-post', '+1 week');
check($reported() === [], 'a post that is not published yet is not reported');

$two->forceFill(['published_at' => now()->addWeek()])->save();
check($reported() === [[route('posts.show', 'second-post')]], 'taking a post offline reports its address, so it is forgotten');

$three->forceFill(['slug' => 'third-post-renamed'])->save();
check($reported() === [[route('posts.show', 'third-post-renamed'), route('posts.show', 'third-post')]], 'a new slug reports the new and the old address');

$three->delete();
check($reported() === [[route('posts.show', 'third-post-renamed')]], 'deleting a published post reports its address');

$page = Page::forceCreate(['title' => 'About', 'slug' => 'about-indexnow', 'description' => 'About', 'content' => '<p>About</p>', 'is_enabled' => true]);
check($reported() === [[route('pages.show', 'about-indexnow')]], 'an enabled page is reported');
$page->forceFill(['is_enabled' => false])->save();
check($reported() === [[route('pages.show', 'about-indexnow')]], 'disabling a page reports its address');

// Pages restricted to roles are never made known, not even by their old address.
$role = Azuriom\Models\Role::query()->first();
$secret = Page::forceCreate(['title' => 'Team', 'slug' => 'team-only', 'description' => 'Team', 'content' => '<p>Team</p>', 'is_enabled' => true]);
$secret->roles()->sync([$role->id]); // as the admin panel does it: roles after saving
check($reported() === [], 'a page restricted to roles is not reported, although its roles come after saving');
$secret->forceFill(['slug' => 'team-only-renamed'])->save();
$secret->forceFill(['is_enabled' => false])->save();
check($reported() === [], 'renaming or disabling a page restricted to roles reports nothing');
$secret->delete();
check($reported() === [], 'deleting a page restricted to roles reports nothing, although the database drops its roles with it');
$public = Page::forceCreate(['title' => 'Public', 'slug' => 'public-page', 'description' => 'Public', 'content' => '<p>Public</p>', 'is_enabled' => true]);
$reported();
$public->delete();
check($reported() === [[route('pages.show', 'public-page')]], 'deleting a public page reports its address');

// --- entries of any other plugin ---------------------------------------------

Illuminate\Support\Facades\Route::get('/indexnow-draft', ['uses' => fn () => '', 'sitemap' => false]);
check(! in_array(url('indexnow-draft'), SiteUrls::all(), true), 'a route marked sitemap => false is not listed by itself'.$label);
Event::listen('indexnow.urls', $vouched = fn () => ! empty($GLOBALS['draftPublic']) ? [url('indexnow-draft')] : []);
$GLOBALS['draftPublic'] = true;
check(in_array(Client::onSiteRoot(url('indexnow-draft')), SiteUrls::all(), true), 'it is listed while its plugin hands it over'.$label);
$GLOBALS['draftPublic'] = false;

check(SiteUrls::pluginPages('indexnow-demo') === [url('indexnow-demo')], 'the public pages of a plugin are found in the route table, without its admin pages');
$item = Item::create(['name' => 'Entry']);
check($reported() === [[url('indexnow-demo')]], 'an entry of a plugin that knows nothing about IndexNow reports the public pages of that plugin');
$item->update(['name' => 'Entry 2']);
Item::create(['name' => 'Another']);
check($reported() === [], 'a plugin page is reported at most once per pause, however much changes');
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')));
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')).'.checked');
$item->delete();
check($reported() === [[url('indexnow-demo')]], 'after the pause, deleting an entry reports the plugin page again');

$author->forceFill(['name' => 'Renamed'.uniqid()])->save();
check($reported() === [], 'models of Azuriom itself without a page of their own report nothing');

// --- addresses handed over by plugins ----------------------------------------

event('indexnow.submit', [[url('/knowledge/setup'), 'https://example.org/elsewhere', 42]]);
check($reported() === [[url('/knowledge/setup')]], 'a plugin can hand over exact addresses; only those of this site go out');

Event::listen('indexnow.urls', fn () => [url('/knowledge'), url('/knowledge/setup'), 'https://example.org/elsewhere']);
$all = SiteUrls::all();
check(in_array(url('/knowledge/setup'), $all, true) && ! in_array('https://example.org/elsewhere', $all, true), 'a plugin adds its addresses to the sitemap and to "Submit all URLs"');
check(in_array(url('indexnow-demo'), $all, true) && ! in_array(url('admin/indexnow-demo'), $all, true), 'the sitemap has the public plugin page, not its admin page');

Event::listen('indexnow.exclude', fn () => [url('/knowledge/')]);
$all = SiteUrls::all();
check(! in_array(url('/knowledge'), $all, true) && in_array(url('/knowledge/setup'), $all, true), 'a page named by indexnow.exclude (noindex) leaves the sitemap, nothing else does');
event('indexnow.submit', [[url('/knowledge'), url('/knowledge/setup')]]);
check($reported() === [[url('/knowledge/setup')]], 'an excluded page is not reported either');
$told = [];
for ($i = 0; $i < 6; $i++) {
    event('indexnow.submit', [[url('/knowledge/often')]]);
    $told[] = count($reported());
}
check($told === [1, 1, 1, 1, 1, 0], 'an address handed over again and again is told five times in ten minutes');

// Gone is only told about what somebody can have heard of: a draft answers 404 to visitors as well.
$site[url('/knowledge/a-draft')] = 404;
event('indexnow.submit', [[url('/knowledge/a-draft')]]);
check($reported() === [], 'an address nobody has heard of is not told to be gone');
$site[url('/knowledge/setup')] = 404;
event('indexnow.submit', [[url('/knowledge/setup')]]);
check($reported() === [[url('/knowledge/setup')]], 'one that was reported before is');
unset($site[url('/knowledge/setup')]);
$site[url('/knowledge/only-listed')] = 410;
Cache::forever('indexnow.sitemap.last', [url('/knowledge/only-listed')]);
event('indexnow.submit', [[url('/knowledge/only-listed')]]);
event('indexnow.submit', [[url('/knowledge/only-listed')]]);
check($reported() === [[url('/knowledge/only-listed')]], 'and so is one the sitemap listed');
event('indexnow.submit', [[url('/knowledge/setup')."\x01", url('/knowledge/setup').' x', url('/knowledge/setup')."\u{FFFE}", url('/knowledge/setup')."\xE9"]]);
Event::listen('indexnow.urls', fn () => [url('/knowledge/typed')."\x01"]);
check($reported() === [] && preg_grep('/typed/', SiteUrls::all()) === [], 'an address with a control character or a space is none');

// --- only what a visitor who is not logged in can open -------------------------

$site[route('posts.show', 'login-post')] = 302;
$post('login-post');
check($reported() === [], 'an address that sends visitors to the login form is not reported');
foreach ([401, 403] as $answer) {
    $site[route('posts.show', "closed-$answer")] = $answer;
    $post("closed-$answer");
}
check($reported() === [], 'an address that answers 401 or 403 is not reported');
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')));
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')).'.checked');
$site[url('indexnow-demo')] = 302;
Item::create(['name' => 'Members only']);
check($reported() === [], 'a plugin page behind a login is not reported');
$opened = fn () => Http::recorded()->filter(fn ($pair) => $pair[0]->method() === 'GET' && $pair[0]->url() === url('indexnow-demo'))->count();
$before = $opened();
Item::create(['name' => 'Still members only']);
Item::create(['name' => 'And again']);
check($reported() === [] && $opened() === $before, 'a page that refused visitors is not opened again with every change (at most once per check pause)');
unset($site[url('indexnow-demo')]);
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')).'.checked');
Item::create(['name' => 'Public again']);
check($reported() === [[url('indexnow-demo')]], 'once public, it is reported with the next change after the check pause (a refused check starts no report pause)');

$site[route('posts.show', 'rebuilt-post')] = 503;
$rebuilt = $post('rebuilt-post');
$rebuilt->delete();
check($reported() === [], 'under maintenance (503) nothing is reported, neither as changed nor as gone');
$site[route('posts.show', 'gone-post')] = 404;
$gone = $post('gone-post');
$reported();
$gone->delete();
check($reported() === [[route('posts.show', 'gone-post')]], 'a page that is gone (404) is reported, so search engines forget it');

$site[route('posts.show', 'unreachable-post')] = 'down';
$post('unreachable-post');
check($reported() === [[route('posts.show', 'unreachable-post')]], 'if the site cannot reach itself, the rules decide');
$site[url('/knowledge/unchecked')] = 'down';
event('indexnow.submit', [[url('/knowledge/unchecked')]]);
check($reported() === [], 'an address handed over by a plugin that could not be checked stays out (no rules decide for it)');
Setting::updateSettings(['maintenance.enabled' => '1', 'maintenance.paths' => ['/news/*']]);
$site[route('posts.show', 'unreachable-maintained')] = 'down';
$post('unreachable-maintained');
check($reported() === [], 'and an address under maintenance stays out (maintenance of single paths)');
Setting::updateSettings(['maintenance.paths' => []]);
$site[route('posts.show', 'unreachable-everywhere')] = 'down';
$post('unreachable-everywhere');
check($reported() === [], 'maintenance of the whole site keeps every address out');
Setting::updateSettings(['maintenance.enabled' => '0', 'maintenance.paths' => []]);
check(Http::recorded()->every(fn ($pair) => $pair[0]->method() === 'POST' || str_starts_with($pair[0]->url(), url('/'))), 'only addresses of this site are ever opened for the check');

// --- switches and failures ---------------------------------------------------

Setting::updateSettings(['indexnow.auto' => '0']);
$post('quiet-post');
event('indexnow.submit', [[url('/knowledge/other')]]);
check($reported() === [], 'with automatic reporting switched off nothing is sent');
Setting::updateSettings(['indexnow.auto' => '1', 'indexnow.key' => null]);
$post('keyless-post');
check($reported() === [], 'without a key nothing is sent');
Setting::updateSettings(['indexnow.key' => Client::generateKey()]);

$status = 500;
$post('failing-post');
$failed = null;
try {
    $reported();
    $failed = false;
} catch (Throwable) {
    $failed = true;
}
check($failed === false, 'a failing IndexNow never disturbs the save');
$status = 200;

Post::whereIn('slug', ['first-post', 'second-post', 'draft-post', 'quiet-post', 'keyless-post', 'failing-post', 'login-post', 'closed-401', 'closed-403', 'unreachable-post', 'unreachable-maintained', 'unreachable-everywhere'])->delete();
$page->delete();
$author->delete();
$reported();

// --- the site's own address, whatever the request says -------------------------

// A request decides url(): its Host, a /index.php in the path, X-Forwarded-Proto.
// Nothing IndexNow caches for everyone or reports may depend on that.
$asRequest = function (string $address, callable $then, string $script = '/index.php') use ($app) {
    $request = Illuminate\Http\Request::create($address, 'GET', [], [], [], [
        'SCRIPT_NAME' => $script, 'SCRIPT_FILENAME' => public_path('index.php'), 'PHP_SELF' => $script,
    ]);
    $before = app('request');
    $app->instance('request', $request);
    app('url')->setRequest($request);

    try {
        return $then();
    } finally {
        $app->instance('request', $before);
        app('url')->setRequest($before);
    }
};
$site_ = Client::siteRoot();
$onSite = fn (array $urls) => $urls !== [] && collect($urls)->every(fn ($url) => (str_starts_with($url, $site_.'/') || $url === $site_) && ! str_contains($url, 'ndex.php'));

foreach (['http://evil.example/sitemap.xml', 'http://localhost/index.php/sitemap.xml', 'http://localhost/%69ndex.php/sitemap.xml'] as $address) {
    Cache::forget('indexnow.sitemap');
    $urls = $asRequest($address, fn () => Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls());
    check($onSite($urls) && $onSite(Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls()), "the sitemap built for a request to $address lists only addresses of the site itself");
}

// The same for a site in a folder, where the way to it can be written in many ways.
$configured = config('app.url');
config(['app.url' => 'http://localhost/site']);
foreach (['/x(1)/../site/index.php/sitemap.xml', '/{x}/../site/index.php/sitemap.xml'] as $path) {
    Cache::forget('indexnow.sitemap');
    $urls = $asRequest('http://localhost'.$path, fn () => Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls(), '/site/index.php');
    check(count($urls) > 3 && collect($urls)->every(fn ($url) => preg_match('#^http://localhost/site(/(?!index\.php|\.\.)|$)#', $url) === 1), "in a folder the sitemap built for $path lists the addresses of the settings");
}
check($asRequest('http://localhost/x(1)/../site/index.php/news', fn () => Client::onSiteRoot(route('posts.index')), '/site/index.php') === 'http://localhost/site/news', 'and what is reported is moved there as well');
config(['app.url' => $configured]);
Cache::forget('indexnow.sitemap');

Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')));
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')).'.checked');
$asRequest('http://10.0.0.5:8080/index.php/vote', fn () => event('indexnow.submit', [[url('/knowledge/forged')]]));
$sent = $reported();
$posts = Http::recorded()->filter(fn ($pair) => $pair[0]->method() === 'POST')->last();
check($sent === [[$site_.'/knowledge/forged']] && $posts[0]->data()['keyLocation'] === Client::keyLocation(setting('indexnow.key'))
    && Http::recorded()->every(fn ($pair) => ! str_contains($pair[0]->url(), '10.0.0.5') && ! str_contains($pair[0]->url(), 'ndex.php')),
    'an address built during a request to another Host and /index.php is checked and reported on the site itself, with its key file there');
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')));
Cache::forget('indexnow.reported.'.sha1(url('indexnow-demo')).'.checked');
$asRequest('http://localhost/index.php/vote', fn () => Reporter::queueOncePerPause([url('indexnow-demo')]));
$asRequest('http://localhost/%69ndex.php/vote', fn () => Reporter::queueOncePerPause([url('indexnow-demo')]));
check($reported() === [[url('indexnow-demo')]], 'other spellings of the site\'s address are one page with one pause');

check(! Client::isOwnHost(Client::siteRoot().':8099/sitemap.xml') && ! Client::isOwnHost('file://'.parse_url(Client::siteRoot(), PHP_URL_HOST).'/etc/passwd')
    && Client::isOwnHost(Client::siteRoot().'/sitemap.xml'), 'another port of the site\'s own name is not the site');
// Laravel would take {…} for a placeholder and leave it out: what remains is another host.
$before = Http::recorded()->count();
Client::fetch('http://{@localhost/}10.0.0.5/x', 1024, 5);
check(parse_url(Http::recorded()->slice($before)->first()[0]->url(), PHP_URL_HOST) === 'localhost', 'an address is asked for as it is written, on the host that was checked');
file_put_contents(public_path('abcdef12.txt'), 'abcdef12');
$verified = Client::verifyKeyFile('abcdef12', url('/redirected.txt'));
@unlink(public_path('abcdef12.txt'));
check($verified['ok'] === false && ($verified['status'] ?? 0) === 302, 'the key file check does not follow redirects');
try {
    Client::keyFileName("abcdef12\n");
    $refused = false;
} catch (InvalidArgumentException) {
    $refused = true;
}
check($refused, 'a key with a trailing line break is no key');

// The sitemap: one build at a time, none right after one died, and a valid file.
Cache::forget('indexnow.sitemap');
Cache::forever('indexnow.sitemap.last', ['http://localhost/last-good']);
Cache::put('indexnow.sitemap.failed', true, 60);
check(Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls() === ['http://localhost/last-good'], 'right after a build died, the sitemap serves the last list instead of building again');
Cache::forget('indexnow.sitemap.failed');
$lock = Cache::lock('indexnow.sitemap.build', 60);
$lock->get();
check(Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls() === ['http://localhost/last-good'], 'while one build runs, others get the last list');
$lock->release();
check(in_array(Client::siteRoot().'/', Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls() ?? [], true) && ! Cache::has('indexnow.sitemap.failed'), 'a build that works replaces the list and clears its mark');
// One that fails leaves the last good list as it is and waits.
$good = Cache::get('indexnow.sitemap.last');
Cache::forget('indexnow.sitemap');
Illuminate\Support\Facades\Schema::rename('pages', 'pages_gone');
$urls = Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls();
Illuminate\Support\Facades\Schema::rename('pages_gone', 'pages');
check(count($good) > 1 && $urls === $good && Cache::get('indexnow.sitemap.last') === $good && Cache::has('indexnow.sitemap.failed') && ! Cache::has('indexnow.sitemap'), 'a build that fails replaces nothing');
Cache::forget('indexnow.sitemap.failed');
$xml = view('indexnow::sitemap', ['urls' => ['http://localhost/a&b']])->render();
check(str_starts_with($xml, '<?xml version="1.0" encoding="UTF-8"?>') && str_contains($xml, '<loc>http://localhost/a&amp;b</loc>'), 'the sitemap file starts with its XML declaration, also with short_open_tag on (ini: '.(int) ini_get('short_open_tag').')');

// The cached sitemap does not outlive a change of what it lists.
Cache::put('indexnow.sitemap', ['http://localhost/stale'], 3600);
$post('sitemap-refresh-'.uniqid());
check(! Cache::has('indexnow.sitemap'), 'saving a post drops the cached sitemap, so a hidden post does not stay listed for an hour');
$reported();
Cache::put('indexnow.sitemap', ['http://localhost/stale'], 3600);
event('indexnow.submit', [[url('/knowledge/setup')]]);
check(! Cache::has('indexnow.sitemap'), 'so does an address a plugin hands over');
$reported();

// Nor does a list during whose making something was taken off the site.
Cache::forget('indexnow.sitemap');
Cache::forever('indexnow.sitemap.last', ['http://localhost/last-good', url('/knowledge/taken-off')]);
$taken = false;
Event::listen('indexnow.urls', function () use (&$taken) {
    $taken || Reporter::unlist([url('/knowledge/taken-off')]);
    $taken = true;

    return [];
});
$urls = Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls();
check($urls === ['http://localhost/last-good'] && ! Cache::has('indexnow.sitemap'), 'a list something was taken off the site during is not stored');
check(count(Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls() ?? []) > 1 && Cache::has('indexnow.sitemap'), 'the next one is');

// Closing a part of the forum closes what is below it, so the list goes as a whole; a post of a visitor changes nothing there.
eval('namespace Azuriom\Plugin\Forum\Models; class Forum extends \Illuminate\Database\Eloquent\Model { protected $guarded = []; } class Post extends Forum {}');
$saved = function (string $class, array $change) {
    $record = (new ('Azuriom\\Plugin\\Forum\\Models\\'.$class))->setRawAttributes(['id' => 1, 'name' => 'A', 'roles' => null], true);
    $record->exists = true;
    $record->forceFill($change)->syncChanges();
    Reporter::changed($record);

    return Cache::has('indexnow.sitemap') && Cache::has('indexnow.sitemap.last');
};
check($saved('Post', ['roles' => '[]']) && $saved('Forum', ['name' => 'B']) && ! $saved('Forum', ['roles' => '[]']), 'closing a part of the forum drops the sitemap, other changes do not');
$reported();

// Azuriom stores the roles of a page after the page: a list built in between does not stay.
$page = Page::forceCreate(['title' => 'Staff', 'slug' => 'staff-room', 'description' => 'Staff', 'content' => '<p>Staff</p>', 'is_enabled' => true]);
$between = Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls();
$page->roles()->sync([$role->id]);
$reported();
Cache::put('indexnow.sitemap.failed', true, 60);
$fallback = Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls();
Cache::forget('indexnow.sitemap.failed');
check(count($fallback) > 1 && ! in_array(route('pages.show', 'staff-room'), $fallback, true), 'nor in the last good one that stands in for it');
check(in_array(route('pages.show', 'staff-room'), $between, true) && ! in_array(route('pages.show', 'staff-room'), Azuriom\Plugin\Indexnow\Controllers\SitemapController::urls(), true), 'a page for some roles does not stay in a sitemap built while it was saved');
// Opened for everyone under a new address, the one it had for some roles stays unknown.
$page->forceFill(['slug' => 'open-room'])->save();
$page->roles()->sync([]);
check($reported() === [[route('pages.show', 'open-room')]], 'the former address of a page for some roles is never reported');
$page->delete();
$reported();

// Entries of plugins are listed by the rule of the plugin for visitors without an account.
final class DemoPolicy
{
    public function view(?User $user, Item $item): bool
    {
        abort_if($item->name === 'Refused with a page', 404);

        return $item->name !== 'Below a closed one';
    }
}
// The rule of Suggest 1.6: its pages are for everybody, but the rule only takes people with an account.
final class DemoMemberPolicy
{
    public function view(User $user, Item $item): bool
    {
        return true;
    }
}
$open = fn (array $values, string $by = 'isOpen') => (new ReflectionMethod(SiteUrls::class, $by))->invoke(null, (new Item())->forceFill($values));
$without = [$open(['name' => 'Below a closed one']), $open(['name' => 'For nobody', 'roles' => []])];
Illuminate\Support\Facades\Gate::policy(Item::class, DemoMemberPolicy::class);
check(! $open(['name' => 'Free']) && $open(['name' => 'Free'], 'isOpenSuggestion') && ! $open(['name' => 'For nobody', 'roles' => []], 'isOpenSuggestion'), 'a rule for people with an account keeps visitors out, only suggestions are open all the same');
Illuminate\Support\Facades\Gate::policy(Item::class, DemoPolicy::class);
check($without === [true, false] && $open(['name' => 'Free']) && ! $open(['name' => 'Below a closed one']) && ! $open(['name' => 'Refused with a page']) && ! $open(['name' => 'Below a closed one'], 'isOpenSuggestion'), 'an entry the plugin itself would not show to a visitor is not listed');

// The report goes to IndexNow and nowhere else.
[$status, $location, $before] = [307, 'http://10.0.0.9/inside', Http::recorded()->count()];
$answer = Client::submitOne(url('/news'));
[$status, $location] = [200, null];
check(! $answer['ok'] && Http::recorded()->count() === $before + 1, 'a redirect of the endpoint is not followed');
$reported();

// A page opened by the visibility check never starts the next check.
$visitor = $app['request'];
$app->instance('request', Illuminate\Http\Request::create('http://localhost/indexnow-demo', 'GET', [], [], [], ['HTTP_USER_AGENT' => Azuriom\Plugin\Indexnow\Reporter::PROBE_AGENT]));
$post('saved-during-a-check-'.uniqid());
event('indexnow.submit', [[url('/knowledge/during-a-check')]]);
$app->instance('request', $visitor);
check($reported() === [], 'what a page saves while the visibility check opens it reports nothing');

// When a page last changed, for the sitemap.
$dated = $post('dated-post', '-3 days');
$dated->timestamps = false;
$dated->forceFill(['updated_at' => now()->subDays(2)->startOfSecond()])->save();
$waited = $post('waited-post', '-1 hour');
$waited->timestamps = false;
$waited->forceFill(['updated_at' => now()->subDays(9)])->save();
$stated = now()->subDays(40)->startOfSecond();
Event::listen('indexnow.dates', fn () => [url('indexnow-demo') => $stated, url('never-listed') => $stated]);
Event::listen('indexnow.dates', fn () => [url('indexnow-demo') => $stated->copy()->subDay()]);
Event::listen('indexnow.dates', fn () => [url('indexnow-demo') => now()->addDay()]);
Event::listen('indexnow.dates', fn () => throw new RuntimeException('a broken plugin'));
$dates = SiteUrls::dates(SiteUrls::all());
$on = fn (string $url) => isset($dates[$url]) ? Illuminate\Support\Carbon::parse($dates[$url])->getTimestamp() : null;
check($on(Client::onSiteRoot(route('posts.show', 'dated-post'))) === $dated->fresh()->updated_at->getTimestamp(), 'a post is dated by its last change'.$label);
check($on(Client::onSiteRoot(route('posts.show', 'waited-post'))) === $waited->fresh()->published_at->getTimestamp(), 'a scheduled post by the moment it appeared, if that is later');
check($on(Client::onSiteRoot(route('posts.index'))) !== null && $on(Client::siteRoot().'/') !== null, 'the home page and the list of posts by their newest post');
check($on(Client::onSiteRoot(url('indexnow-demo'))) === $stated->getTimestamp(), 'plugins state dates: the newest counts, none from the future, a broken one costs only its own');
check(! isset($dates[Client::onSiteRoot(url('never-listed'))]), 'a date lists no address');

Setting::updateSettings(['indexnow.serve_sitemap' => '1']);
Cache::forget('indexnow.sitemap');
$served = app(Azuriom\Plugin\Indexnow\Controllers\SitemapController::class)->index(Illuminate\Http\Request::create('http://localhost/sitemap.xml'));
$etag = (string) $served->headers->get('ETag');
check($etag !== '' && str_contains($served->getContent(), '<lastmod>'.$stated->toAtomString().'</lastmod>'), 'the sitemap carries the dates and an ETag');
$again = app(Azuriom\Plugin\Indexnow\Controllers\SitemapController::class)->index(Illuminate\Http\Request::create('http://localhost/sitemap.xml', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]));
check($again->getStatusCode() === 304 && $again->getContent() === '', 'an unchanged sitemap answers 304');
$dated->delete();
$waited->delete();
$reported();

// One plugin that fails does not take the other addresses with it.
Event::listen('indexnow.urls', fn () => throw new RuntimeException('stale route cache'));
$all = SiteUrls::all();
check(in_array(url('/knowledge/setup'), $all, true) && in_array(Client::siteRoot().'/', $all, true), 'a plugin whose list fails is left out, the rest of the sitemap stays');
Event::forget('indexnow.urls');

// Bodies are read only up to a limit.
check(Client::verifyKeyFile(str_repeat('a', 4096), url('/big-key.txt'))['ok'] === false, 'a key file far longer than a key is not read to its end');
check(UrlSource::fromSitemap(url('/big-sitemap.xml')) === [], 'a sitemap over the size limit is not read');
check(UrlSource::fromSitemap(url('/small-sitemap.xml')) === ['http://localhost/x'], 'a normal sitemap still is');

// Switching on keeps the verified address; switching on again retires the old key file.
$admin = app(Azuriom\Plugin\Indexnow\Controllers\Admin\AdminController::class);
$admin->enable();
$first = setting('indexnow.key');
$admin->enable();
$second = setting('indexnow.key');
check($first !== $second && ! is_file(public_path($first.'.txt')) && is_file(public_path($second.'.txt')) && setting('indexnow.site') === rtrim(url('/'), '/'),
    'switching on again retires the old key file, and the verified address is kept as the site\'s address');
$admin->disable();

// The site's address is the configured one; a stored address only refines it (run-2).
$configured = rtrim((string) config('app.url'), '/');
$host = parse_url($configured, PHP_URL_HOST);
$stored = function (?string $site) { Azuriom\Models\Setting::updateSettings(['indexnow.site' => $site]); return Client::siteRoot(); };
check($stored('http://other-host.example') === $configured && $stored('http://'.$host.':8098') === $configured, 'a stored address on another host or port is not used');
check($stored('http://'.$host.'/%69ndex.php') === $configured && $stored('http://'.$host.'/index.php') === $configured, 'nor is one that names the front controller, however it is spelled');
check($stored('https://'.$host.'/folder') === 'https://'.$host.'/folder', 'the scheme and folder the site really answers under are kept');
$once = Client::onSiteRoot(rtrim(url('/'), '/').'/news/a');
check(parse_url(url('/'), PHP_URL_SCHEME) === 'https' || ($once === 'https://'.$host.'/folder/news/a' && Client::onSiteRoot($once) === $once), 'moving an address onto the site twice changes nothing the second time');
$stored(null);
// A request that arrives with an IPv6 host in brackets: route() encodes the brackets, the move still recognises its root.
$before = $app['request'];
$bracketed = Illuminate\Http\Request::create('http://[2001:db8::1]/sitemap.xml');
$app->instance('request', $bracketed);
$app['url']->setRequest($bracketed);
$moved = Client::onSiteRoot('http://%5B2001:db8::1%5D/news/a');
$app->instance('request', $before);
$app['url']->setRequest($before);
check($moved === $configured.'/news/a', 'an address built under a bracketed host is moved onto the site like any other ('.$moved.')');
Azuriom\Models\Setting::updateSettings(['indexnow.key' => str_repeat('a', 32)]);
$admin->index();
check(setting('indexnow.site') === null, 'opening the admin page stores nothing (a GET changes nothing)');
Azuriom\Models\Setting::updateSettings(['indexnow.key' => null]);
Setting::updateSettings(['indexnow.key' => Client::generateKey()]);

// The certificate came after the installation: APP_URL still says http, and some plugins build on it.
$stored('https://localhost');
$moved = $asRequest('https://localhost/news', fn () => [Client::onSiteRoot('http://localhost/knowledge/x'), Client::onSiteRoot('https://localhost/knowledge/x'), Client::onSiteRoot('http://elsewhere.example/x')]);
$stored(null);
check($moved === ['https://localhost/knowledge/x', 'https://localhost/knowledge/x', 'http://elsewhere.example/x'], 'an address built on APP_URL counts as one of the site, whatever the request looks like');

// --- the admin page ------------------------------------------------------------

// It only counts the addresses: the sitemap is not fetched over HTTP on every view.
$seenBefore = Http::recorded()->count();
app(Azuriom\Plugin\Indexnow\Controllers\Admin\AdminController::class)->index();
app(Azuriom\Plugin\Indexnow\Controllers\Admin\AdminController::class)->index();
$asked = Http::recorded()->slice($seenBefore)->filter(fn ($pair) => str_contains($pair[0]->url(), 'sitemap'))->count();
check($asked <= 1, 'the admin page reads a sitemap at most once in ten minutes, not on every view'.$label);

// Side actions are Azuriom's grey button with the one small rule for light mode; no grey or blue outlines.
$view = file_get_contents(plugin_path('indexnow/resources/views/admin/index.blade.php'));
check(str_contains($view, "plugin_asset('indexnow', 'css/admin.css')") && substr_count($view, 'btn-secondary indexnow-btn-side') === 3
    && ! preg_match('/btn-outline-(secondary|primary)|btn-link link-danger/', $view) && count(file(plugin_path('indexnow/assets/css/admin.css'))) <= 15,
    'the admin page draws side buttons in Azuriom\'s grey with its small rule, dangerous ones outlined in red'.$label);

// The page saves every setting by itself: only that changes, and it loads anew where the site counts addresses.
$ours = fn () => array_map(fn (string $name) => setting('indexnow.'.$name), ['sitemap' => 'sitemap', 'auto' => 'auto', 'serve_sitemap' => 'serve_sitemap']);
$save = function (array $data, string $accept = 'application/json') use ($admin) {
    try {
        return $admin->update(Illuminate\Http\Request::create('http://localhost/admin/indexnow', 'POST', $data, server: ['HTTP_ACCEPT' => $accept]));
    } catch (Illuminate\Validation\ValidationException $e) {
        return array_keys($e->errors());
    }
};
Setting::updateSettings(['indexnow.sitemap' => url('/my-map.xml'), 'indexnow.auto' => '1', 'indexnow.serve_sitemap' => '0']);
check($save(['auto' => '0'])->getData(true) === ['reload' => false] && $ours() === ['sitemap' => url('/my-map.xml'), 'auto' => '0', 'serve_sitemap' => '0'], 'a switch is saved alone and leaves the others as they are'.$label);
check($save(['sitemap' => 'https://elsewhere.example/sitemap.xml']) === ['sitemap'] && setting('indexnow.sitemap') === url('/my-map.xml'), 'an address of another site is refused at its field'.$label);
check($save(['sitemap' => ''])->getData(true) === ['reload' => true] && $ours() === ['sitemap' => null, 'auto' => '0', 'serve_sitemap' => '0'], 'emptied, the address of the site itself counts again'.$label);
$flag = Azuriom\Plugin\Indexnow\Providers\RouteServiceProvider::flagPath();
$on = [$save(['serve_sitemap' => '1'])->getData(true), is_file($flag), setting('indexnow.serve_sitemap'), setting('indexnow.auto')];
$save(['auto' => '1']);
$kept = is_file($flag);
$save(['serve_sitemap' => '0']);
check($on === [['reload' => true], true, '1', '0'] && $kept && ! is_file($flag), 'the sitemap is served from the switch on, whatever else is saved meanwhile, and no longer once it is off'.$label);
check($save(['auto' => '0', 'serve_sitemap' => '0', 'sitemap' => url('/my-map.xml')], 'text/html')->isRedirect() && $ours() === ['sitemap' => url('/my-map.xml'), 'auto' => '0', 'serve_sitemap' => '0'], 'without scripts all of them are saved at once'.$label);
Setting::updateSettings(['indexnow.sitemap' => null, 'indexnow.auto' => '1']);
check(str_contains($view, 'id="indexnowState"') && ! str_contains(preg_replace('#<noscript>.*?</noscript>#s', '', $view), 'form="indexnowSettings"'), 'and the page has no button for it'.$label);

// Every language has every text.
$keys = fn (string $file) => array_keys(require $file);
$files = glob(plugin_path('indexnow/resources/lang/*/admin.php'));
check(count($files) === 19 && array_filter($files, fn (string $file) => array_diff($keys(plugin_path('indexnow/resources/lang/en/admin.php')), $keys($file)) !== []) === [], 'all 19 languages have all texts'.$label);

echo $failures === 0 ? "All feature checks passed$label.".PHP_EOL : "$failures feature check(s) failed$label.".PHP_EOL;
exit($failures === 0 ? 0 : 1);
