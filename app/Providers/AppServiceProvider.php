<?php

declare(strict_types=1);

namespace App\Providers;

use App\Otp\Email\EmailSender;
use App\Otp\Email\LaravelMailEmailSender;
use App\Otp\Email\NullEmailSender;
use App\Otp\Sms\LocalEchoSmsSender;
use App\Otp\Sms\NullSmsSender;
use App\Otp\Sms\OperatorRelaySmsSender;
use App\Otp\Sms\SmsSender;
use App\Support\TrustedProxies;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SmsSender::class, function (): SmsSender {
            $driver = config('ridemate.sms.driver');

            return match ($driver) {
                // The default, and it throws. RideMate has no production SMS
                // provider, and a sender that silently discarded would produce
                // a deployment where sign-in looks fine and no member can get
                // in. See NullSmsSender.
                'null' => new NullSmsSender,

                // Fails closed in its own constructor if the environment is
                // not local, so a leaked configuration value cannot activate
                // it on a real deployment.
                'local_echo' => new LocalEchoSmsSender,

                // Pilot sign-in: no SMS is sent, and an operator relays the
                // code. Outside local and testing its constructor also demands
                // ridemate.sms.operator_relay_acknowledged, so this value on
                // its own cannot put live passcodes on a server's disk.
                'operator_relay' => new OperatorRelaySmsSender,

                // Not a fallback to null: an unrecognised driver is a
                // configuration mistake, and quietly substituting something
                // would hide it until a member complained.
                default => throw new InvalidArgumentException(
                    'Unknown SMS driver. Set RIDEMATE_SMS_DRIVER to a supported value.',
                ),
            };
        });

        // `SendRegistrationPasscode` and `SendEmailPasscode` inject this. The
        // binding decides HOW an email passcode is delivered; it does not
        // decide what an email address entitles anyone to. The default still
        // refuses, so a deployment that configures nothing fails closed rather
        // than routing passcodes wherever MAIL_MAILER happens to point.
        $this->app->singleton(EmailSender::class, function (): EmailSender {
            $driver = config('ridemate.email.driver');

            return match ($driver) {
                // The default, and it throws. Selecting a provider is a
                // deliberate act; the alternative — quietly discarding, or
                // handing the passcode to Laravel's stock mailer, which logs
                // it — is worse than refusing. See NullEmailSender.
                'null' => new NullEmailSender,

                // Production delivery, through Laravel's own mail stack. Which
                // transport that is belongs to config/mail.php and not to this
                // file: the adapter names no provider. Resolved through the
                // container so the framework injects the Mailer, and its
                // constructor refuses a production deployment sitting on a
                // mailer that records rather than delivers.
                'laravel_mail' => $this->app->make(LaravelMailEmailSender::class),

                // Same rule as SMS: an unrecognised driver is a configuration
                // mistake, and substituting the refusing sender would turn a
                // typo into a silent downgrade nobody notices until a provider
                // is configured and still nothing arrives.
                default => throw new InvalidArgumentException(
                    'Unknown email driver. Set RIDEMATE_EMAIL_DRIVER to a supported value.',
                ),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Validated here so a malformed RIDEMATE_TRUSTED_PROXIES stops the
        // deployment at boot rather than failing on the first request.
        TrustedProxies::configured();

        $this->defineRateLimiters();
    }

    /**
     * The coarse per-IP limits, named so routes can reference them.
     *
     * Defined here rather than inline on a route so the budgets sit beside
     * each other and come from configuration. The routes that use them arrive
     * with the contract; the definitions are exercised directly by tests until
     * then.
     *
     * A request with no resolvable IP buckets into one shared buffer rather
     * than escaping the limit entirely. That is deliberately the pessimistic
     * choice: sharing a limit is an inconvenience, having none is a hole.
     */
    private function defineRateLimiters(): void
    {
        $limits = [
            'rm-otp-request' => 'otp_request_per_ip_per_hour',
            'rm-otp-verify' => 'otp_verify_per_ip_per_hour',
            'rm-auth-refresh' => 'refresh_per_ip_per_hour',
            // Registration's own buckets. Deliberately not the sign-in ones:
            // a shared name is a shared bucket, so a registration attempt
            // would be able to spend a member's ability to sign in.
            'rm-registration-start' => 'registration_start_per_ip_per_hour',
            'rm-registration-otp-request' => 'registration_otp_request_per_ip_per_hour',
            'rm-registration-otp-verify' => 'registration_otp_verify_per_ip_per_hour',
            'rm-registration-complete' => 'registration_complete_per_ip_per_hour',
        ];

        foreach ($limits as $name => $key) {
            $budget = $this->budget($key);

            RateLimiter::for($name, static fn (Request $request): Limit => Limit::perHour($budget)
                ->by($request->ip() ?? 'unknown'));
        }
    }

    private function budget(string $key): int
    {
        $value = config("ridemate.rate_limits.$key");

        if (! is_numeric($value) || (int) $value < 1) {
            throw new RuntimeException("ridemate.rate_limits.$key is not a usable limit.");
        }

        return (int) $value;
    }
}
