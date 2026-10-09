<?php

namespace Tests\Feature\Api\V1\Mobile;

use App\Integrations\Cloudinary\CloudinaryClient;
use App\Integrations\Fcm\FcmClient;
use App\Integrations\Gemini\Exceptions\GeminiQuotaException;
use App\Integrations\Gemini\GeminiGenerationResult;
use App\Integrations\Gemini\GeminiModelRouter;
use App\Jobs\Analysis\AnalyseDrinkJob;
use App\Jobs\Push\SendPushJob;
use App\Models\Beer\BeerBeer;
use App\Models\Beer\BeerBrewery;
use App\Models\Cellar\CellarWine;
use App\Models\Integration\IntegrationOauthState;
use App\Models\Media\MediaAsset;
use App\Models\Push\PushDevice;
use App\Models\User;
use App\Services\Library\LibraryMatchService;
use App\Services\Push\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'media.cloudinary.cloud_name' => 'demo',
            'media.cloudinary.api_key' => 'key',
            'media.cloudinary.api_secret' => 'secret',
            'media.env_segment' => 'testing',
            'services.mobile.oauth_return_allowlist' => ['nexus://oauth'],
            'services.spotify.client_id' => 'test-client-id',
            'services.spotify.client_secret' => 'test-client-secret',
            'services.spotify.redirect' => 'http://127.0.0.1:80/spotify/callback',
            'services.spotify.frontend_redirect' => 'http://nexus.test/spotify',
        ]);
    }

    public function test_meta_is_public_and_exposes_cloudinary_delivery_config_without_secrets(): void
    {
        $response = $this->getJson('/api/v1/meta')->assertOk();

        $response->assertJsonPath('api_version', 'v1')
            ->assertJsonPath('media.cloud_name', 'demo')
            ->assertJsonStructure(['min_app_version' => ['ios', 'android'], 'features', 'media' => ['variants']]);

        $this->assertContains('card_hd', $response->json('media.variants'));
        $this->assertStringNotContainsString('secret', $response->getContent());
    }

    public function test_device_registration_is_idempotent_scoped_and_hides_token(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $token = str_repeat('a', 40);

        $this->postJson('/api/v1/devices', ['platform' => 'ios', 'push_token' => $token, 'device_name' => 'iPhone'])
            ->assertCreated()
            ->assertJsonMissingPath('push_token');

        $this->postJson('/api/v1/devices', ['platform' => 'ios', 'push_token' => $token, 'app_version' => '1.0.1'])
            ->assertOk();

        $this->assertDatabaseCount('push_devices', 1);

        $this->getJson('/api/v1/devices')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.push_token');

        $this->postJson('/api/v1/devices', ['platform' => 'windows', 'push_token' => $token])
            ->assertUnprocessable();
    }

    public function test_cannot_delete_another_users_device(): void
    {
        $owner = User::factory()->create();
        $device = PushDevice::query()->create([
            'user_id' => $owner->id,
            'platform' => 'android',
            'push_token' => str_repeat('b', 40),
        ]);

        Sanctum::actingAs(User::factory()->create());
        $this->deleteJson('/api/v1/devices/'.$device->id)->assertNotFound();

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/v1/devices/'.$device->id)->assertNoContent();
        $this->assertDatabaseCount('push_devices', 0);
    }

    public function test_analysis_finished_queues_one_push_per_device_with_deep_link(): void
    {
        Queue::fake();
        $this->mock(FcmClient::class, fn (MockInterface $m) => $m->shouldReceive('enabled')->andReturnTrue());

        $user = User::factory()->create();
        foreach (['c', 'd'] as $char) {
            PushDevice::query()->create(['user_id' => $user->id, 'platform' => 'ios', 'push_token' => str_repeat($char, 40)]);
        }
        $wine = CellarWine::query()->create(['user_id' => $user->id, 'name' => 'Kanonkop Pinotage']);

        app(PushService::class)->analysisFinished($wine, 'cellar_wine');

        Queue::assertPushed(SendPushJob::class, 2);
        Queue::assertPushed(SendPushJob::class, fn (SendPushJob $job) => $job->data['route'] === '/cellar/wines/'.$wine->id);
    }

    public function test_push_is_a_no_op_when_fcm_is_not_configured(): void
    {
        Queue::fake();
        config(['services.fcm.project_id' => null, 'services.fcm.credentials' => null]);

        $user = User::factory()->create();
        PushDevice::query()->create(['user_id' => $user->id, 'platform' => 'ios', 'push_token' => str_repeat('e', 40)]);

        $this->assertSame(0, app(PushService::class)->toUser($user->id, 'Hi', 'There'));
        Queue::assertNothingPushed();
    }

    public function test_capture_identify_uploads_to_cloudinary_and_returns_prefilled_fields(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->mockCloudinaryUpload();
        $this->mockGemini(json_encode([
            'kind' => 'wine',
            'confidence' => 0.91,
            'fields' => ['name' => 'Pinotage', 'producer_name' => 'Kanonkop', 'vintage' => '2019', 'invented' => 'x'],
        ]));

        $response = $this->post('/api/v1/capture/identify', [
            'file' => UploadedFile::fake()->image('label.jpg', 800, 1200),
            'hint' => 'wine',
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('media.collection', 'capture')
            ->assertJsonPath('identification.kind', 'wine')
            ->assertJsonPath('identification.fields.producer_name', 'Kanonkop')
            ->assertJsonPath('identification.fields.vintage', 2019)
            ->assertJsonMissingPath('identification.fields.invented');

        $this->assertStringContainsString('/capture/', (string) $response->json('media.public_id'));
    }

    public function test_capture_identify_surfaces_quota_as_429(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->mockCloudinaryUpload();
        $this->mock(GeminiModelRouter::class, function (MockInterface $m): void {
            $m->shouldReceive('generateJson')->andThrow(new GeminiQuotaException(retryAfterSeconds: 42));
        });

        $this->post('/api/v1/capture/identify', [
            'file' => UploadedFile::fake()->image('label.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(429)
            ->assertJsonPath('retry_after', 42);
    }

    public function test_capture_commit_creates_wine_with_cover_and_queues_analysis(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $asset = MediaAsset::factory()->create(['user_id' => $user->id, 'collection' => 'capture']);

        $response = $this->postJson('/api/v1/capture/commit', [
            'media_id' => $asset->id,
            'kind' => 'wine',
            'rating' => 4.5,
            'fields' => ['name' => 'Pinotage', 'producer_name' => 'Kanonkop', 'vintage' => 2019],
        ])->assertCreated()
            ->assertJsonPath('kind', 'wine')
            ->assertJsonPath('analysis_status', 'pending');

        $wine = CellarWine::query()->findOrFail($response->json('id'));
        $this->assertSame('/cellar/wines/'.$wine->id, $response->json('route'));
        $this->assertSame($asset->id, (int) $wine->media_asset_id);
        Queue::assertPushed(AnalyseDrinkJob::class);
    }

    public function test_capture_commit_beer_reuses_brewery_by_name(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $brewery = BeerBrewery::query()->create(['name' => 'Devil\'s Peak', 'source' => BeerBrewery::SOURCE_MANUAL]);
        $asset = MediaAsset::factory()->create(['user_id' => $user->id, 'collection' => 'capture']);

        $response = $this->postJson('/api/v1/capture/commit', [
            'media_id' => $asset->id,
            'kind' => 'beer',
            'fields' => ['name' => 'King\'s Blockhouse IPA', 'brewery' => 'devil\'s peak', 'abv' => 6.0],
        ])->assertCreated();

        $beer = BeerBeer::query()->findOrFail($response->json('id'));
        $this->assertSame($brewery->id, (int) $beer->beer_brewery_id);
        $this->assertDatabaseCount('beer_breweries', 1);
    }

    public function test_capture_commit_rejects_another_users_media(): void
    {
        $asset = MediaAsset::factory()->create(['user_id' => User::factory()->create()->id, 'collection' => 'capture']);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/capture/commit', [
            'media_id' => $asset->id,
            'kind' => 'spirit',
            'fields' => ['name' => 'Inverroche Amber'],
        ])->assertNotFound();
    }

    public function test_isbn_queries_are_normalised_for_open_library(): void
    {
        $service = app(LibraryMatchService::class);

        $this->assertSame('isbn:9780141439518', $service->normaliseQuery('978-0-14-143951-8'));
        $this->assertSame('isbn:014143951X', $service->normaliseQuery('0 14 143951 x'));
        $this->assertSame('pride and prejudice', $service->normaliseQuery(' pride and prejudice '));
        $this->assertNull($service->isbn('12345'));
    }

    public function test_oauth_connect_rejects_unlisted_return_url(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/spotify/connect?return_to='.urlencode('https://evil.example/steal'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('return_to');

        $this->getJson('/api/v1/spotify/connect?return_to='.urlencode('nexus://oauthx'))
            ->assertUnprocessable();
    }

    public function test_oauth_callback_returns_to_the_app_scheme_when_requested(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/spotify/connect?return_to='.urlencode('nexus://oauth/spotify'))->assertOk();
        $state = IntegrationOauthState::query()->where('user_id', $user->id)->value('state');

        $this->get('/spotify/callback?error=access_denied&state='.$state)
            ->assertRedirect('nexus://oauth/spotify?connected=0&error=access_denied');
    }

    private function mockGemini(string $text): void
    {
        $this->mock(GeminiModelRouter::class, function (MockInterface $m) use ($text): void {
            $m->shouldReceive('generateJson')
                ->once()
                ->withArgs(fn ($input, $system, $vision, $config = [], $schema = null) => is_array($input)
                    && str_contains((string) $input[1]['uri'], '/t_nexus_analysis/')
                    && $input[1]['mime_type'] === 'image/jpeg'
                    && $vision === true
                    && ($schema['required'] ?? null) === ['kind', 'confidence', 'fields'])
                ->andReturn(new GeminiGenerationResult($text, 'gemini-test'));
        });
    }

    private function mockCloudinaryUpload(): void
    {
        $this->mock(CloudinaryClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('upload')
                ->andReturnUsing(function ($file, array $options = []) {
                    $id = (string) ($options['public_id'] ?? 'nexus/testing/users/1/capture/ulid');

                    return [
                        'public_id' => $id,
                        'asset_id' => 'asset_cap',
                        'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/'.$id.'.jpg',
                        'format' => 'jpg',
                        'resource_type' => 'image',
                        'bytes' => 12345,
                        'width' => 800,
                        'height' => 1200,
                        'version' => 1,
                        'etag' => 'etag',
                        'folder' => $options['folder'] ?? null,
                        'asset_folder' => $options['asset_folder'] ?? null,
                    ];
                });
        });
    }
}
