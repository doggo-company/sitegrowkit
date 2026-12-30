<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * 認証まわりの回数制限。
 *
 * ログインの制限は Fortify の `LoginRateLimiter` に数え方を任せる
 * （GHSA-j2hx-42rj-gx4f）。ここに数え方の写しを持つと、部品が直っても
 * 写しは古いまま残る。だから鍵の文字列ではなく、**実際の送信**で確かめる。
 */
final class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_間違いが続くと6回目で止まる(): void
    {
        $user = User::factory()->create();

        $this->failFiveTimes($user->email);

        $this->attempt($user->email, 'wrong-password')->assertTooManyRequests();
        // 止まっている間は、正しいパスワードでも入れない
        $this->attempt($user->email, 'password')->assertTooManyRequests();
        $this->assertGuest();
    }

    /** **数えるのは入力の文字ではなく、その人。** 途中でメールアドレスが変わっても数え直さない */
    public function test_回数は入力された文字ではなく利用者で数える(): void
    {
        $user = User::factory()->create(['email' => 'before@example.com']);

        $this->failFiveTimes('before@example.com');
        $user->forceFill(['email' => 'after@example.com'])->save();

        $this->attempt('after@example.com', 'wrong-password')->assertTooManyRequests();
    }

    public function test_登録の無いメールアドレスも6回目で止まる(): void
    {
        $this->failFiveTimes('nobody@example.com');

        $this->attempt('nobody@example.com', 'wrong-password')->assertTooManyRequests();
    }

    // ── 正しい人を締め出さない ────────────────────────────────

    public function test_4回間違えても次に正しければ入れる(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 4; $i++) {
            $this->attempt($user->email, 'wrong-password')->assertRedirect();
        }

        $this->attempt($user->email, 'password');
        $this->assertAuthenticatedAs($user);
    }

    public function test_別の場所から間違えられても本人は入れる(): void
    {
        $user = User::factory()->create();

        $this->failFiveTimes($user->email, '203.0.113.9');
        $this->attempt($user->email, 'wrong-password', '203.0.113.9')->assertTooManyRequests();

        $this->attempt($user->email, 'password', '198.51.100.7');
        $this->assertAuthenticatedAs($user);
    }

    public function test_同じ場所の別の利用者は巻き込まれない(): void
    {
        [$locked, $other] = User::factory()->count(2)->create()->all();

        $this->failFiveTimes($locked->email);

        $this->attempt($other->email, 'password');
        $this->assertAuthenticatedAs($other);
    }

    public function test_1分たてばまた入れる(): void
    {
        $user = User::factory()->create();

        $this->failFiveTimes($user->email);
        $this->attempt($user->email, 'password')->assertTooManyRequests();

        $this->travel(61)->seconds();

        $this->attempt($user->email, 'password');
        $this->assertAuthenticatedAs($user);
    }

    /** 文字列でない入力は、制限の計算で落ちずに入力の誤りとして返る */
    public function test_文字列でないメールアドレスは入力の誤りになる(): void
    {
        $this->post(route('login.store'), ['email' => ['a@example.com'], 'password' => 'x'])
            ->assertRedirect()
            ->assertSessionHasErrors('email');
    }

    // ── ログイン以外の入口 ──────────────────────────────────

    /** ログインからやり直しても、二要素認証の回数は続きから数える */
    public function test_二要素認証は6回目で止まりやり直しても続く(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->withTwoFactor()->create();

        $this->attempt($user->email, 'password')->assertRedirect(route('two-factor.login'));

        for ($i = 0; $i < 5; $i++) {
            // 間違えると login.id が消えるので、毎回の入口をそろえる
            $this->withSession(['login.id' => $user->id])
                ->post(route('two-factor.login.store'), ['recovery_code' => 'wrong'])
                ->assertRedirect();
        }

        $this->flushSession();
        $this->attempt($user->email, 'password')->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'wrong'])->assertTooManyRequests();
    }

    public function test_パスワードの確認は7回目で止まる(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($user)
                ->post(route('password.confirm.store'), ['password' => 'wrong-password'])
                ->assertRedirect();
        }

        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertTooManyRequests();
    }

    /** 再設定のメールは、同じ人へ 1 分に 1 通まで */
    public function test_再設定のメールは続けて送られない(): void
    {
        $this->skipUnlessFortifyHas(Features::resetPasswords());
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);
        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    private function failFiveTimes(string $email, string $ip = '127.0.0.1'): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->attempt($email, 'wrong-password', $ip)->assertRedirect();
        }

        $this->assertGuest();
    }

    /** @return TestResponse<Response> */
    private function attempt(string $email, string $password, string $ip = '127.0.0.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('login.store'), ['email' => $email, 'password' => $password]);
    }
}
