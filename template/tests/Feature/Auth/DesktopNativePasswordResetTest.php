<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

/**
 * SiteGrowKit アプリが Docker なしで作ったサイト（`.agentcms/local/native.json` がある）は、メールを外へ送らない。
 * 「パスワードを忘れた」の画面は送ったふりをせず、アプリから再設定画面を開く道を案内する。
 */
class DesktopNativePasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private string $mark;

    private bool $created = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
        $this->mark = base_path('.agentcms/local/native.json');
    }

    protected function tearDown(): void
    {
        if ($this->created) {
            @unlink($this->mark);
        }

        parent::tearDown();
    }

    private function markAsDesktopNative(): void
    {
        if (is_file($this->mark)) {
            $this->markTestSkipped('この作業ツリーには既に native.json がある（消さないために飛ばす）');
        }
        @mkdir(dirname($this->mark), 0700, true);
        file_put_contents($this->mark, '{"version":1}');
        $this->created = true;
    }

    public function test_server_sites_keep_the_email_form(): void
    {
        $this->app['env'] = 'local';

        $this->get(route('password.request'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/ForgotPassword')->where('desktopNative', false));
    }

    public function test_desktop_native_sites_point_to_the_app_instead_of_email(): void
    {
        $this->markAsDesktopNative();
        $this->app['env'] = 'local';

        $this->get(route('password.request'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/ForgotPassword')->where('desktopNative', true));
    }

    public function test_the_mark_alone_does_not_switch_outside_local(): void
    {
        $this->markAsDesktopNative();
        $this->app['env'] = 'production';

        $this->get(route('password.request'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('desktopNative', false));
    }
}
