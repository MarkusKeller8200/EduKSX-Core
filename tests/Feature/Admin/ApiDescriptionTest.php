<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\ApiDescription;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use LogicException;

/** API-Beschreibung mit Scalar und Swagger UI (#606, KONZEPT-ADMINSEITEN D3, ADS13, ADS14). */
final class ApiDescriptionTest extends TestCase
{
    private const INTERNAL = ['purgeTerms', 'Alles leeren', 'syncTerms', 'SyncState', 'Abgleich', 'internalPath', 'Interner Pfad', 'checksum', 'debug', 'internalKey', 'x-eduksx-internal', 'intern'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', ['abilities' => ['developer.read' => ['scope_action' => 'admin', 'label' => 'Entwickler']], 'roles' => ['reader' => [], 'editor' => [], 'admin' => ['developer.read']]]);
        $app['config']->set('eduksx.security_headers.script_src', ['https://fremd.example']);
        $app['config']->set('eduksx.admin_pages', ['middleware' => ['web', 'auth'], 'pages' => ['api' => [
            'enabled' => true, 'ability' => 'developer.read', 'view' => 'scalar', 'swagger_view' => 'swagger', 'spec' => __DIR__.'/../../Fixtures/openapi/konsole-v1.json',
        ]]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Abilities::registerGates(fn (mixed $user): array => (array) $user->roles);
        AdminPages::renderUsing(fn (string $view, array $data) => response()->json(['view' => $view] + $data));
    }

    protected function tearDown(): void
    {
        AdminPages::renderUsing(null);
        $this->app['env'] = 'testing';   // sonst fragen die Migrationen beim Aufräumen nach
        parent::tearDown();
    }

    private function as(string $role): self
    {
        $this->actingAs(new GenericUser(['id' => 'konto-1', 'roles' => [$role]]));

        return $this;
    }

    public function test_internal_parts_are_missing_in_every_public_output(): void
    {
        foreach (['/api/openapi.json', '/api/postman.json'] as $url) {
            $body = (string) $this->get($url)->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->getContent();
            foreach (self::INTERNAL as $word) {
                $this->assertStringNotContainsString($word, $body, "{$url}: {$word}");
            }
            $this->assertStringContainsString('Begriff anlegen', $body);
        }
        $spec = json_decode((string) $this->get('/api/openapi.json')->getContent());
        $this->assertSame(['/v1/terms', '/v1/terms/{term}'], array_keys(get_object_vars($spec->paths)));
        $this->assertSame(['terms'], array_column($spec->tags, 'name'));
        $this->assertSame(['name'], $spec->components->schemas->Term->required);
        $this->assertSame(['Term', 'Link'], array_keys(get_object_vars($spec->components->schemas)));
        $this->assertSame(['token'], array_keys(get_object_vars($spec->components->securitySchemes)));
        $this->assertEquals(new \stdClass, $spec->components->schemas->Term->properties->extra);   // {} bleibt {}
    }

    public function test_full_version_only_with_developer_right(): void
    {
        foreach (['/admin/api', '/admin/api/swagger', '/admin/api/openapi.json', '/admin/api/postman.json'] as $url) {
            $this->as('editor')->get($url)->assertForbidden();
            $response = $this->as('admin')->get($url)->assertOk();
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        }
        $this->assertStringContainsString('syncTerms', (string) $this->as('admin')->get('/admin/api/openapi.json')->getContent());
        $this->assertStringContainsString('Interner Abgleich', (string) $this->as('admin')->get('/admin/api/postman.json')->getContent());
    }

    public function test_both_viewers_use_the_same_description_and_talk_only_to_the_own_server(): void
    {
        config(['eduksx.security_headers.script_policy' => 'off']);
        $specs = [];
        foreach (['/api/docs' => ['scalar', 'scalar'], '/api/swagger' => ['swagger', 'swagger']] as $url => [$view, $viewer]) {
            $response = $this->get($url)->assertOk()->assertJsonPath('view', $view)->assertJsonPath('api.viewer', $viewer)->assertJsonPath('api.full', false);
            $specs[] = $response->json('api.spec_url');
            $policy = (string) $response->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("connect-src 'self';", $policy);
            $this->assertStringContainsString("default-src 'self';", $policy);
            $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+'$/", $policy);
            $this->assertStringNotContainsString('fremd.example', $policy);
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        }
        $this->assertSame(['/api/openapi.json', '/api/openapi.json'], $specs);
        $this->as('admin')->get('/admin/api')->assertJsonPath('api.spec_url', '/admin/api/openapi.json')->assertJsonPath('api.swagger_url', '/admin/api/swagger');
        $this->assertStringNotContainsString("connect-src 'self';", (string) $this->get('/admin/api/openapi.json')->headers->get('Content-Security-Policy'));
    }

    public function test_writing_calls_are_off_in_production(): void
    {
        $this->get('/api/docs')->assertJsonPath('api.write', true);
        config(['app.env' => 'production']);
        $this->app['env'] = 'production';
        $this->get('/api/docs')->assertJsonPath('api.write', false);
        config(['eduksx.admin_pages.pages.api.write_in_production' => true]);
        $this->get('/api/docs')->assertJsonPath('api.write', true);
    }

    public function test_postman_collection(): void
    {
        $collection = ApiDescription::postman();
        $this->assertSame('https://schema.getpostman.com/json/collection/v2.1.0/collection.json', $collection['info']['schema']);
        $this->assertSame(['terms'], array_column($collection['item'], 'name'));
        $requests = array_column(array_column($collection['item'][0]['item'], 'request'), null, 'description');
        $names = array_column($collection['item'][0]['item'], 'request', 'name');
        $this->assertCount(1, $requests);
        $this->assertSame('{{baseUrl}}/v1/terms?q=a%20b', $names['Begriffe auflisten']['url']['raw']);
        $this->assertSame([['limit', '20', true], ['q', 'a b', false]], array_map(fn (array $q): array => [$q['key'], $q['value'], $q['disabled']], $names['Begriffe auflisten']['url']['query']));
        $this->assertSame(['v1', 'terms', ':term'], $names['Begriff']['url']['path']);
        $this->assertSame('7', $names['Begriff']['url']['variable'][0]['value']);
        $this->assertSame(['name' => 'Klasse', 'state' => 'draft', 'links' => [['url' => '']], 'extra' => null], json_decode($names['Begriff anlegen']['body']['raw'], true));
        $this->assertSame('', array_column($collection['variable'], 'value', 'key')['token']);
    }

    public function test_configuration(): void
    {
        config(['eduksx.admin_pages.pages.api' => ['enabled' => true, 'ability' => 'developer.read', 'view' => 'x', 'spec' => '/gibt/es/nicht', 'public' => false]]);
        $problems = implode("\n", AdminPages::problems());
        $this->assertStringContainsString('swagger_view', $problems);
        $this->assertStringContainsString('OpenAPI-Datei', $problems);
        $this->assertFalse(AdminPages::publicApi());
        $this->expectException(LogicException::class);
        ApiDescription::spec();
    }
}
