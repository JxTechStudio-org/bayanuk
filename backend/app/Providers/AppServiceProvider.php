<?php

namespace App\Providers;

use App\Services\AI\AIService;
use App\Services\AI\PrismAIService;
use App\Services\Auth\GuestDocumentClaimer;
use App\Services\Security\ClamAvScanner;
use App\Services\Security\VirusScanner;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AIService::class, PrismAIService::class);

        $this->app->singleton(VirusScanner::class, function () {
            return new ClamAvScanner(
                (string) config('services.clamav.host', 'clamav'),
                (int) config('services.clamav.port', 3310),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Technical Plan section 8: rate limits per IP, guest token, and user.
        RateLimiter::for('api', function (Request $request) {
            $perMinute = (int) config('bayanuk.api_rate_limit_per_minute', 60);

            $tooManyRequests = function (Request $request, array $headers) {
                return response()->json([
                    'error' => [
                        'code' => 'too_many_requests',
                        'message' => __('messages.too_many_requests'),
                    ],
                ], 429, $headers);
            };

            $user = $request->user();
            $guestToken = $request->header('X-Guest-Token');
            $requester = 'ip:'.$request->ip();

            if ($user) {
                $requester = 'user:'.$user->getAuthIdentifier();
            } elseif (is_string($guestToken) && preg_match(GuestDocumentClaimer::FORMAT, $guestToken)) {
                $requester = 'guest:'.hash('sha256', $guestToken);
            }

            // The processing page polls the status every 2 seconds (integration contract, section 6),
            // 30 requests a minute for each open document. Status polls have their own count for each
            // document, so two open documents never use up the limit of the other requests.
            if ($request->routeIs('documents.status')) {
                $statusPerMinute = (int) config('bayanuk.status_rate_limit_per_minute', 60);
                $document = (string) $request->route('id');

                return [
                    Limit::perMinute($statusPerMinute)->by('status:'.$document.':'.$requester)->response($tooManyRequests),
                    Limit::perMinute($statusPerMinute * 5)->by('status-ip:'.$request->ip())->response($tooManyRequests),
                ];
            }

            $limits = [
                Limit::perMinute($perMinute)->by('ip:'.$request->ip())->response($tooManyRequests),
            ];

            if ($requester !== 'ip:'.$request->ip()) {
                $limits[] = Limit::perMinute($perMinute)->by($requester)->response($tooManyRequests);
            }

            return $limits;
        });
    }
}
