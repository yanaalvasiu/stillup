<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class OpenApiTest extends TestCase
{
    public function test_spec_documents_every_v1_route_with_security(): void
    {
        $spec = Yaml::parseFile(base_path('../../packages/contracts/openapi.yaml'));
        $documented = [];
        foreach ($spec['paths'] as $path => $ops) {
            foreach ($ops as $verb => $op) {
                if ($verb === 'parameters') {
                    continue;
                }
                $this->assertArrayHasKey('security', $op, "$verb $path must state its auth requirement");
                $documented[] = strtoupper($verb).' '.preg_replace('/\{(\w+)\}/', '{}', $path);
            }
        }

        $actual = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
                $actual[] = $verb.' '.preg_replace('/\{(\w+)\}/', '{}', substr($route->uri(), 6));
            }
        }

        $this->assertEqualsCanonicalizing($actual, $documented);
    }
}
