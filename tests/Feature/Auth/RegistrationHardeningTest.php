<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

function signUp(int $n, array $overrides = []): TestResponse
{
    // Each sign-up logs the new user in; log out so the next one is a guest again.
    auth()->logout();

    return test()->post(route('register.store'), [
        'name' => "Person {$n}",
        'email' => "person{$n}@example.com",
        'password' => 'password',
        'password_confirmation' => 'password',
        ...$overrides,
    ]);
}

/*
| Registration throttle (D-M3-15: 5 per IP per hour)
*/

test('five sign-ups per IP per hour are allowed, the sixth is refused', function () {
    Notification::fake();

    foreach (range(1, CreateNewUser::MAX_REGISTRATIONS_PER_HOUR) as $n) {
        signUp($n)->assertSessionHasNoErrors();
    }

    signUp(6)->assertSessionHasErrors('email');

    expect(User::where('email', 'person6@example.com')->exists())->toBeFalse()
        ->and(User::count())->toBe(CreateNewUser::MAX_REGISTRATIONS_PER_HOUR);
});

test('the limit resets after an hour', function () {
    Notification::fake();

    foreach (range(1, CreateNewUser::MAX_REGISTRATIONS_PER_HOUR) as $n) {
        signUp($n);
    }

    $this->travel(61)->minutes();

    signUp(6)->assertSessionHasNoErrors();
    expect(User::where('email', 'person6@example.com')->exists())->toBeTrue();
});

test('the limit is per IP', function () {
    Notification::fake();

    foreach (range(1, CreateNewUser::MAX_REGISTRATIONS_PER_HOUR) as $n) {
        signUp($n);
    }

    auth()->logout();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->post(route('register.store'), [
            'name' => 'Other Network', 'email' => 'other@example.com',
            'password' => 'password', 'password_confirmation' => 'password',
        ])->assertSessionHasNoErrors();

    expect(User::where('email', 'other@example.com')->exists())->toBeTrue();
});

test('failed validation attempts do not count toward the limit', function () {
    Notification::fake();

    foreach (range(1, 8) as $n) {
        signUp($n, ['password_confirmation' => 'mismatch'])->assertSessionHasErrors('password');
    }

    signUp(99)->assertSessionHasNoErrors();
    expect(User::where('email', 'person99@example.com')->exists())->toBeTrue();
});

/*
| Email delivery failures
*/

function breakMail(): void
{
    Notification::swap(new class
    {
        public function __call($method, $args)
        {
            throw new RuntimeException('SMTP down');
        }
    });
}

test('if the verification email fails, sign-up still succeeds and the verify page explains', function () {
    breakMail();

    signUp(1)->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));

    $user = User::where('email', 'person1@example.com')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->currentWorkspace)->not->toBeNull();

    // The dashboard sends an unverified user to the verify page, which shows the notice.
    $this->followingRedirects()->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-test="verification-email-failed"', false)
        ->assertSee('Resend verification email');
});

test('a failing resend shows the notice instead of an error page', function () {
    $user = User::factory()->unverified()->create();
    breakMail();

    $this->actingAs($user)->post(route('verification.send'))->assertRedirect();
    $this->actingAs($user)->get(route('verification.notice'))
        ->assertOk()
        ->assertSee('data-test="verification-email-failed"', false);
});

test('when mail works, the verification email is sent as before', function () {
    Notification::fake();

    signUp(1);

    Notification::assertSentTo(User::where('email', 'person1@example.com')->first(), VerifyEmail::class);
});
