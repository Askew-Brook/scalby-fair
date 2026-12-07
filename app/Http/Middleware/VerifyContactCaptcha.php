<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class VerifyContactCaptcha
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('statamic.forms.submit') || $request->route('form')?->handle() !== 'contact') {
            return $next($request);
        }

        $message = 'Please complete the security check and try again.';

        Validator::make($request->only('cf-turnstile-response'), [
            'cf-turnstile-response' => [
                'bail', 'required', 'string', 'max:2048',
                function (string $attribute, mixed $value, Closure $fail) use ($request, $message): void {
                    if (! $this->verify($value, $request->ip())) {
                        $fail($message);
                    }
                },
            ],
        ], [
            'cf-turnstile-response.required' => $message,
            'cf-turnstile-response.string' => $message,
            'cf-turnstile-response.max' => $message,
        ])->validateWithBag('form.contact');

        return $next($request);
    }

    private function verify(string $token, ?string $ip): bool
    {
        $secret = config('services.turnstile.secret_key');
        $testKey = in_array($secret, [
            '1x0000000000000000000000000000000AA',
            '2x0000000000000000000000000000000AA',
            '3x0000000000000000000000000000000AA',
        ], true);

        if (! $secret || ! config('services.turnstile.site_key') || ($testKey && ! app()->environment('local', 'testing'))) {
            return false;
        }

        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(3)->timeout(8)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ]);
        } catch (ConnectionException) {
            return false;
        }

        if (! $response->successful() || $response->json('success') !== true) {
            return false;
        }

        // Cloudflare's dummy keys omit action and always return example.com.
        return $testKey || (
            $response->json('action') === 'contact'
            && $response->json('hostname') === config('services.turnstile.hostname')
        );
    }
}
