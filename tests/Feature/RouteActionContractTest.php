<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

class RouteActionContractTest extends TestCase
{
    public function test_registered_application_routes_reference_public_controller_actions(): void
    {
        $invalid = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (! str_starts_with($action, 'App\\Http\\Controllers\\')) {
                continue;
            }
            [$controller, $method] = array_pad(explode('@', $action, 2), 2, '__invoke');
            if (! method_exists($controller, $method) || ! (new ReflectionMethod($controller, $method))->isPublic()) {
                $invalid[] = $route->uri().' → '.$action;
            }
        }

        $this->assertSame([], $invalid, implode("\n", $invalid));
    }
}
