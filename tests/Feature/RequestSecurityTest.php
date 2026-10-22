<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Session\TokenMismatchException;
use Tests\TestCase;

class RequestSecurityTest extends TestCase
{
    public function test_sessions_round_trip_authentication_state_as_json(): void
    {
        $session = app('session')->driver();
        $session->start();
        $session->put('member_id', 42);
        $session->save();

        $payload = $session->getHandler()->read($session->getId());

        $this->assertSame(42, json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['member_id']);

        $restored = new Store($session->getName(), $session->getHandler(), $session->getId(), config('session.serialization'));
        $restored->start();

        $this->assertSame(42, $restored->get('member_id'));
    }

    public function test_vereinsflieger_iframe_keeps_its_request_forgery_exception(): void
    {
        $this->app['env'] = 'local';
        $request = Request::create('/vf/iframe', 'POST');
        $request->setLaravelSession(app('session')->driver());

        $response = app(PreventRequestForgery::class)->handle($request, fn () => response()->noContent());

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_other_cross_site_posts_still_require_a_csrf_token(): void
    {
        $this->app['env'] = 'local';
        $request = Request::create('/protected', 'POST');
        $request->headers->set('Sec-Fetch-Site', 'cross-site');
        $request->setLaravelSession(app('session')->driver());

        $this->expectException(TokenMismatchException::class);

        app(PreventRequestForgery::class)->handle($request, fn () => response()->noContent());
    }
}
