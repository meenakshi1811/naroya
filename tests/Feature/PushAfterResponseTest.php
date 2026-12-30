<?php

namespace Tests\Feature;

use App\Http\Controllers\NotificationController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PushAfterResponseTest extends TestCase
{
    public function test_push_waits_until_the_response_has_been_sent(): void
    {
        $this->app->useStoragePath(sys_get_temp_dir() . '/noraya-push-test-' . uniqid());
        $credentials = storage_path('app/firebase/doctor-app-firebase-adminsdk.json');
        mkdir(dirname($credentials), 0777, true);
        mkdir(storage_path('logs'), 0777, true);
        file_put_contents($credentials, json_encode(['project_id' => 'test-project']));
        Cache::put('fcm_access_token:' . md5('firebase/doctor-app-firebase-adminsdk.json'), 'test-access-token', 60);
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'sent'])]);

        (new NotificationController())->sendAfterResponse('device', 'Title', 'Body', 'doctor', ['appointmentId' => '7'], 'test');
        Http::assertNothingSent();

        $this->app->terminate(); // what the kernel does after sending the response

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['message']['token'] === 'device'
            && $request['message']['data']['appointmentId'] === '7');
    }
}
