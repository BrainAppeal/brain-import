<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Support;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle middleware that answers API requests with local JSON files instead of sending them.
 *
 * Register it before the first HTTP client is created:
 *
 *     $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['fixture_api'] = $api->middleware();
 *
 * The request "GET /api/events?page=2" with "Accept-Language: de" is answered with the first existing file of
 * "events.page-2.de.json" in the configured directories. "/api/events/101" becomes "events-101[.de].json" and
 * "/api/search?q=…&offset=20" becomes "search.offset-20.json".
 * Missing files result in a 404 response. Later directories act as fallback for earlier ones.
 */
final class JsonFixtureApi
{
    /**
     * @var list<string>
     */
    public array $requests = [];

    /**
     * @param list<string> $directories
     */
    public function __construct(private array $directories) {}

    /**
     * @param list<string> $directories
     */
    public function useDirectories(array $directories): void
    {
        $this->directories = $directories;
    }

    public function middleware(): \Closure
    {
        return fn(callable $handler): \Closure => fn(RequestInterface $request, array $options): PromiseInterface => Create::promiseFor($this->respond($request));
    }

    private function respond(RequestInterface $request): Response
    {
        $uri = $request->getUri();
        $name = str_replace('/', '-', trim(preg_replace('#^/api/#', '', $uri->getPath()), '/'));
        parse_str($uri->getQuery(), $query);
        if (isset($query['page'])) {
            $name .= '.page-' . (int)$query['page'];
        }
        if (isset($query['offset'])) {
            $name .= '.offset-' . (int)$query['offset'];
        }
        if ($language = $request->getHeaderLine('Accept-Language')) {
            $name .= '.' . $language;
        }
        $this->requests[] = $name;
        foreach ($this->directories as $directory) {
            $file = rtrim($directory, '/') . '/' . $name . '.json';
            if (is_file($file)) {
                return new Response(200, ['Content-Type' => 'application/json'], file_get_contents($file));
            }
        }
        return new Response(404);
    }
}
