<?php

namespace Noo\CraftLocaleRedirect;

use Craft;
use craft\web\Application;
use craft\web\Response;
use GuzzleHttp\Psr7\Uri;
use yii\base\Module as BaseModule;

class Module extends BaseModule
{
    public function init(): void
    {
        Craft::setAlias('@Noo/CraftLocaleRedirect', __DIR__);

        parent::init();

        $app = Craft::$app;
        if ($app instanceof Application) {
            // Redirect during init, through an instance-level handler: Yii runs those before
            // class-level ones, such as the one Blitz serves cached pages from. Waiting for
            // EVENT_BEFORE_REQUEST lets Blitz answer a cached root page before we can redirect.
            $app->onInit(fn () => $this->handleRedirect($app));
        }
    }

    private function handleRedirect(Application $app): void
    {
        $request = $app->getRequest();

        // Craft spends one use of a token as soon as it is looked up, which the
        // action check below does. Redirecting would end the request before the
        // token's route runs, and a limited-use token may not survive a second one.
        if (
            !$request->getIsSiteRequest()
            || $request->getIsActionRequest()
            || $request->getHadToken()
            || $request->getIsPreview()
            || $request->getIsLivePreview()
            || $request->getMethod() !== 'GET'
        ) {
            return;
        }

        $config = $app->getConfig()->getConfigFromFile('locale-redirect');
        $sites = $app->getSites();
        $currentSite = $sites->getCurrentSite();

        if (!is_array($config) || in_array($currentSite->handle, $config['excludeSites'] ?? [], true)) {
            return;
        }

        $currentSiteBaseUrl = $currentSite->getBaseUrl();
        $primarySiteBaseUrl = $sites->getPrimarySite()->getBaseUrl();

        // Without base URLs there is nothing to derive locale prefixes from,
        // and resolve() requires them.
        if ($currentSiteBaseUrl === null || $primarySiteBaseUrl === null) {
            return;
        }

        // getPathInfo() has already decoded the path, losing encoded separators
        // and literal plus signs. Keep the client-visible path and mount intact.
        $path = explode('?', $request->getUrl(), 2)[0];
        $base = rtrim($request->getBaseUrl(), '/');
        if (str_starts_with($path . '/', $request->getScriptUrl() . '/') || $this->isResourceRequest($app, $path, $base)) {
            return;
        }
        $response = $app->getResponse();
        if (rtrim($path, '/') === $base) {
            // A site token names the site to show, such as a disabled one an editor is
            // checking. Negotiating a language would send it to another site's address.
            if ($request->getSiteToken() !== null) {
                return;
            }
            // Both the negotiated redirect and the root page vary by language.
            $response->getHeaders()->add('Vary', 'Accept-Language');
            $bypass = $config['bypassParam'] ?? 'localeRedirect';
            if ($bypass !== '' && $request->getQueryParam($bypass) === 'off') {
                return;
            }
        }

        $decision = (new RedirectResolver)->resolve(
            rawPath: $path,
            hostInfo: $request->getHostInfo(),
            baseUrl: $base,
            currentSiteBaseUrl: $currentSiteBaseUrl,
            primarySiteBaseUrl: $primarySiteBaseUrl,
            acceptLanguage: $request->getHeaders()->get('Accept-Language', ''),
            localeUrlMap: $this->getLocaleUrlMap($sites->getAllSites()),
            config: $config,
        );

        if ($decision === null) {
            return;
        }

        $url = new Uri($decision->url);
        $query = $request->getQueryStringWithoutPath();
        // Craft removes the first rewrite parameter. Remove any additional
        // copies without decoding or coalescing unrelated query parameters.
        $pathParam = $app->getConfig()->getGeneral()->pathParam;
        if ($query !== '' && $pathParam) {
            $query = implode('&', array_filter(explode('&', $query), static fn (string $pair): bool =>
                urldecode(explode('=', $pair, 2)[0]) !== $pathParam
            ));
        }
        if ($query !== '') {
            $url = $url->withQuery(($url->getQuery() === '' ? '' : $url->getQuery() . '&') . $query);
        }
        // Yii's redirect() converts relative Locations to absolute URLs using
        // the request host. Keep our origin-relative Location intact.
        $response->getHeaders()->set('Cache-Control', 'private, no-store');
        $header = $request->getIsAjax() ? ($request->getIsPjax() ? 'X-Pjax-Url' : 'X-Redirect') : 'Location';
        $response->getHeaders()->set($header, (string) $url);
        $response->format = Response::FORMAT_RAW;
        $response->setStatusCode($decision->statusCode);
        $app->end(0, $response);
    }

    /**
     * Craft serves CP resources after init, so leave them for it to handle.
     * The resource base URL usually includes the mount, but accept it either way.
     */
    private function isResourceRequest(Application $app, string $path, string $base): bool
    {
        $resourceBase = Craft::getAlias($app->getConfig()->getGeneral()->resourceBaseUrl, false);
        $resourceBase = is_string($resourceBase) ? parse_url($resourceBase, PHP_URL_PATH) : null;
        if (!is_string($resourceBase) || ($resourceBase = rtrim($resourceBase, '/')) === '') {
            return false;
        }

        $mountRelative = str_starts_with($path . '/', $base . '/') ? substr($path, strlen($base)) : $path;

        return str_starts_with($path . '/', $resourceBase . '/') || str_starts_with($mountRelative . '/', $resourceBase . '/');
    }

    /**
     * Map each locale to the base URLs of all sites using it, in site order.
     * The resolver decides per request which entry is a valid redirect
     * target; collecting every URL keeps this map request-independent and
     * lets the prefix bail check recognize all canonical prefixes.
     *
     * @param \craft\models\Site[] $sites
     * @return array<string, list<string>>
     */
    private function getLocaleUrlMap(array $sites): array
    {
        $map = [];

        foreach ($sites as $site) {
            $locale = LocaleFilter::primaryLanguage($site->getLanguage());
            $baseUrl = $site->getBaseUrl();

            if ($baseUrl !== null) {
                $map[$locale][] = $baseUrl;
            }
        }

        return $map;
    }
}
