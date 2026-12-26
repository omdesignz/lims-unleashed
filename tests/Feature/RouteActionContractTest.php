<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use ReflectionMethod;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class RouteActionContractTest extends TestCase
{
    /** Earlier file manager, board and timeline screens that no registered route renders any more. */
    private const UNREACHABLE = [
        'Components/CreateBoardListForm.vue',
        'Components/Board.vue',
        'Components/ISORevisionTimeline.vue',
        'Components/file-manager/',
        'Pages/Folders/',
        'Pages/ModernFolders/',
        'Shared/Layouts/FilemanagerLayout.vue',
        'Shared/confirm-password-modal.vue',
    ];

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

    public function test_pages_only_name_routes_that_exist_and_send_them_the_right_method(): void
    {
        $routes = Route::getRoutes()->getRoutesByName();
        $problems = [];

        foreach ($this->pages() as $file => $source) {
            // A name built from `delete` or `restore` stands for both of its branches.
            $source = preg_replace('/`([\w.-]+)\.\$\{[^`}]*\?\s*["\'](\w+)["\']\s*:\s*["\'](\w+)["\']\s*\}`/', "'$1.$2'); route('$1.$3'", $source);

            preg_match_all('/(?:\.(get|post|put|patch|delete)\(\s*)?\broute\(\s*["\']([\w.-]+)["\']\s*[,)]/', $source, $calls, PREG_SET_ORDER);
            foreach ($calls as [, $method, $name]) {
                if (! isset($routes[$name])) {
                    $problems[] = "{$file}: {$name} does not exist";
                } elseif ($method !== '' && array_intersect([Str::upper($method), ...$this->spoofedMethods($method, $source)], $routes[$name]->methods()) === []) {
                    $problems[] = "{$file}: {$name} does not accept {$method}";
                }
            }

            foreach ($this->catalogues($source) as $prefix) {
                foreach (['index' => 'GET', 'store' => 'POST', 'update' => 'PUT', 'destroy' => 'GET', 'restore' => 'GET'] as $action => $method) {
                    if (! in_array($method, ($routes["{$prefix}.{$action}"] ?? null)?->methods() ?? [], true)) {
                        $problems[] = "{$file}: {$prefix}.{$action} does not accept {$method}";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($problems)), implode("\n", array_unique($problems)));
    }

    public function test_every_text_a_page_asks_for_exists_in_portuguese(): void
    {
        $missing = [];
        foreach ($this->pages() as $file => $source) {
            preg_match_all('/\b(?:\$?t|trans)\(\s*["\'](gestlab\.[\w.-]+[\w])["\']\s*[,)]/', $source, $keys);
            foreach ($keys[1] as $key) {
                if (! is_string(trans($key, locale: 'pt')) || trans($key, locale: 'pt') === $key) {
                    $missing[] = "{$file}: {$key}";
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), implode("\n", array_unique($missing)));
    }

    /** @return list<string> methods a page with file uploads names in `_method` while it posts */
    private function spoofedMethods(string $method, string $source): array
    {
        preg_match_all('/\b_method:\s*["\'](\w+)["\']/', $source, $matches);

        return $method === 'post' ? array_map(Str::upper(...), $matches[1]) : [];
    }

    /** @return list<string> */
    private function catalogues(string $source): array
    {
        preg_match_all('/<ReferenceCatalogManager[^>]*?\sroute-prefix="([^"]+)"/', $source, $matches);

        return $matches[1];
    }

    /** @return iterable<string, string> reachable page source without comments, by path */
    private function pages(): iterable
    {
        foreach (Finder::create()->files()->in(resource_path('js'))->name(['*.vue', '*.js', '*.mjs'])->notName('ziggy.js') as $file) {
            if (Str::startsWith($file->getRelativePathname(), self::UNREACHABLE)) {
                continue;
            }

            yield $file->getRelativePathname() => preg_replace(['/<!--.*?-->/s', '~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $file->getContents());
        }
    }
}
