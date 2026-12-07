<?php

namespace Tests\Feature;

use App\Mail\ContactEnquiry;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Form;
use Tests\TestCase;

class ContactCaptchaTest extends TestCase
{
    private array $existingIds;

    private array $originalRecipients;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();
        config([
            'services.turnstile.site_key' => 'site-key',
            'services.turnstile.secret_key' => 'secret-key',
            'services.turnstile.hostname' => 'scalby-fair.test',
        ]);

        $this->existingIds = Form::find('contact')->submissions()->map->id()->all();
        $settings = globalSet('site');
        $this->originalRecipients = collect([
            'contact_form_recipient_email' => 'committee@example.com',
            'stall_booking_recipient_email' => 'stalls@example.com',
            'walk_booking_recipients' => [['name' => 'Walk organiser', 'email' => 'walk@example.com']],
        ])->map(function ($value, $key) use ($settings) {
            $original = $settings->get($key);
            $settings->set($key, $value);

            return $original;
        })->all();
    }

    protected function tearDown(): void
    {
        Form::find('contact')->submissions()
            ->reject(fn ($submission) => in_array($submission->id(), $this->existingIds, true))
            ->each->deleteQuietly();

        foreach ($this->originalRecipients as $key => $value) {
            globalSet('site')->set($key, $value);
        }

        parent::tearDown();
    }

    public function test_contact_page_renders_the_widget_without_exposing_the_secret(): void
    {
        $this->get('/contact')->assertOk()
            ->assertSee('data-sitekey="site-key"', false)
            ->assertSee('data-action="contact"', false)
            ->assertSee('https://challenges.cloudflare.com/turnstile/v0/api.js', false)
            ->assertDontSee('secret-key');
    }

    #[DataProvider('recipients')]
    public function test_verified_enquiries_are_saved_and_sent_once_to_the_correct_recipient(string $type, string $recipient): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::response($this->verified())]);

        $this->from('/contact')->post($this->endpoint(), $this->enquiry($type))
            ->assertRedirect('/contact?sent=1#contact-form')->assertSessionHasNoErrors();

        Mail::assertSent(ContactEnquiry::class, fn ($mail) => $mail->hasTo($recipient)
            && $mail->enquiry['email'] === 'visitor@example.com');
        Mail::assertSentCount(1);
        $submission = Form::find('contact')->submissions()
            ->reject(fn ($submission) => in_array($submission->id(), $this->existingIds, true))->sole();
        $this->assertSame($type, $submission->get('enquiry_type'));
        $this->assertNull($submission->get('cf-turnstile-response'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $request['secret'] === 'secret-key' && $request['response'] === 'valid-token');
    }

    public static function recipients(): array
    {
        return [
            'general' => ['general', 'committee@example.com'],
            'stalls' => ['stalls', 'stalls@example.com'],
            'walk' => ['walk', 'walk@example.com'],
        ];
    }

    #[DataProvider('rejectedResponses')]
    public function test_rejected_checks_neither_save_nor_email_an_enquiry(array|string $body, int $status): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::response($body, $status)]);

        $this->assertBlocked($this->enquiry());
    }

    public static function rejectedResponses(): array
    {
        return [
            'invalid' => [['success' => false, 'error-codes' => ['invalid-input-response']], 200],
            'expired or reused' => [['success' => false, 'error-codes' => ['timeout-or-duplicate']], 200],
            'wrong hostname' => [['success' => true, 'hostname' => 'other.example', 'action' => 'contact'], 200],
            'wrong action' => [['success' => true, 'hostname' => 'scalby-fair.test', 'action' => 'login'], 200],
            'missing metadata' => [['success' => true], 200],
            'malformed response' => ['not json', 200],
            'service error' => [['success' => true], 503],
        ];
    }

    #[DataProvider('invalidTokens')]
    public function test_missing_or_malformed_tokens_are_blocked_without_calling_cloudflare(mixed $token): void
    {
        Http::fake();

        $this->assertBlocked(array_replace($this->enquiry(), ['cf-turnstile-response' => $token]));
        Http::assertNothingSent();
    }

    public static function invalidTokens(): array
    {
        return ['missing' => [null], 'empty' => [''], 'array' => [['token']], 'oversized' => [str_repeat('a', 2049)]];
    }

    public function test_a_verification_timeout_blocks_the_enquiry(): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::failedConnection()]);

        $this->assertBlocked($this->enquiry());
    }

    public function test_missing_credentials_block_the_enquiry(): void
    {
        config(['services.turnstile.secret_key' => null]);
        Http::fake();

        $this->assertBlocked($this->enquiry());
        Http::assertNothingSent();
    }

    public function test_official_dummy_keys_work_in_local_tests(): void
    {
        config(['services.turnstile.secret_key' => '1x0000000000000000000000000000000AA']);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true, 'hostname' => 'example.com'])]);

        $this->from('/contact')->post($this->endpoint(), $this->enquiry())->assertSessionHasNoErrors();
        Mail::assertSentCount(1);
    }

    public function test_dummy_keys_cannot_be_used_in_production(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->app['env'] = 'production';
        config(['services.turnstile.secret_key' => '1x0000000000000000000000000000000AA']);
        Http::fake();

        $this->assertBlocked($this->enquiry());
        Http::assertNothingSent();
    }

    public function test_json_submissions_cannot_bypass_the_check(): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false])]);

        $this->postJson($this->endpoint(), $this->enquiry())->assertUnprocessable()
            ->assertJsonValidationErrors('cf-turnstile-response');
        $this->assertNoSubmissionOrMail();
    }

    public function test_other_forms_do_not_require_a_contact_captcha(): void
    {
        Http::fake();

        $this->postJson(route('statamic.forms.submit', ['form' => 'newsletter']), [])
            ->assertUnprocessable()->assertJsonMissingValidationErrors('cf-turnstile-response');
        Http::assertNothingSent();
    }

    private function assertBlocked(array $data): void
    {
        $this->from('/contact')->post($this->endpoint(), $data)->assertRedirect('/contact')
            ->assertSessionHasErrors('cf-turnstile-response', errorBag: 'form.contact');
        $this->assertNoSubmissionOrMail();
    }

    private function assertNoSubmissionOrMail(): void
    {
        Mail::assertNothingSent();
        $this->assertEqualsCanonicalizing($this->existingIds, Form::find('contact')->submissions()->map->id()->all());
    }

    private function endpoint(): string
    {
        return route('statamic.forms.submit', ['form' => 'contact']);
    }

    private function verified(): array
    {
        return ['success' => true, 'hostname' => 'scalby-fair.test', 'action' => 'contact'];
    }

    private function enquiry(string $type = 'general'): array
    {
        return [
            'name' => 'CAPTCHA Test',
            'email' => 'visitor@example.com',
            'enquiry_type' => $type,
            'message' => 'Local automated CAPTCHA test enquiry.',
            'consent' => '1',
            'website' => '',
            'cf-turnstile-response' => 'valid-token',
            '_redirect' => '/contact?sent=1#contact-form',
        ];
    }
}
