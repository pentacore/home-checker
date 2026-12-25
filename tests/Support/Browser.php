<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A browser of its own, for tests with several sessions of one person at once. It keeps the cookies it is sent, as they
 * were sent, and every request starts the way one does on a server: nobody is signed in but by what the cookies say. The
 * test client alone keeps the user and the session of the request before.
 */
final class Browser
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly TestCase $test) {}

    /**
     * Sessions in files, so that they outlive the store that wrote them.
     */
    public static function useStoredSessions(): string
    {
        $directory = sys_get_temp_dir().'/homechecker-sessions-'.bin2hex(random_bytes(8));
        mkdir($directory);
        config(['session.driver' => 'file', 'session.files' => $directory]);

        return $directory;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function get(string $uri, array $data = []): TestResponse
    {
        return $this->send('GET', $uri, $data);
    }

    /**
     * With the CSRF token as the pages of the app send it: read from the cookie at the time of the request.
     *
     * @param  array<string, mixed>  $data
     */
    public function post(string $uri, array $data = []): TestResponse
    {
        return $this->send('POST', $uri, $data, ['HTTP_X_XSRF_TOKEN' => $this->cookies['XSRF-TOKEN'] ?? '']);
    }

    /**
     * A call of the app's own pages to the API, which the session signs in.
     */
    public function api(string $uri): TestResponse
    {
        return $this->send('GET', $uri, server: ['HTTP_REFERER' => 'http://localhost/dashboard', 'HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * Whether the browser is signed in, by asking for a page that needs it.
     */
    public function isSignedIn(): bool
    {
        return $this->get('/settings/profile')->getStatusCode() === 200;
    }

    /**
     * Closes the browser: the session is gone, a remember cookie stays.
     */
    public function restart(): void
    {
        unset($this->cookies[config()->string('session.cookie')]);
    }

    /**
     * A cookie as a script of the page or the person would change it.
     */
    public function setCookie(string $name, string $value): void
    {
        $this->cookies[$name] = $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $server
     */
    private function send(string $method, string $uri, array $data = [], array $server = []): TestResponse
    {
        $this->forgetRequestState();

        $response = $this->test->call($method, $uri, $data, $this->cookies, [], $server);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < now()->getTimestamp()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        $this->forgetRequestState();

        return $response;
    }

    /**
     * What a new process would not have: the user, the open session and the cookies waiting to be sent.
     */
    private function forgetRequestState(): void
    {
        resolve('auth')->forgetGuards();
        resolve('session')->forgetDrivers();
        resolve('cookie')->flushQueuedCookies();

        app()->forgetInstance('session.store');
        app()->forgetInstance('redirect');
    }
}
