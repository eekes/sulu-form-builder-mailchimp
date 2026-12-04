<?php

declare(strict_types=1);

namespace Eekes\Sulu\FormBuilderMailchimpBundle\Tests\Unit;

use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationException;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationRequest;
use Eekes\Sulu\FormBuilderBundle\Domain\Entity\Form;
use Eekes\Sulu\FormBuilderBundle\Domain\Entity\Submission;
use Eekes\Sulu\FormBuilderBundle\Domain\Model\SubmittedValue;
use Eekes\Sulu\FormBuilderMailchimpBundle\MailchimpClient;
use Eekes\Sulu\FormBuilderMailchimpBundle\MailchimpIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(MailchimpIntegration::class)]
#[CoversClass(MailchimpClient::class)]
final class MailchimpIntegrationTest extends TestCase
{
    /**
     * @var list<array{method: string, url: string, body: mixed, auth: mixed}>
     */
    private array $calls = [];

    public function testAVisitorIsAddedOrUpdatedInTheAudienceWithDoubleOptIn(): void
    {
        $result = $this->integration()->execute($this->request(['email' => 'Jane@Example.com', 'first_name' => 'Jane', 'last_name' => 'Doe'], ['audience' => 'list1']));

        self::assertTrue($result->succeeded);
        self::assertCount(1, $this->calls);
        self::assertSame('PUT', $this->calls[0]['method']);
        self::assertSame('https://us21.api.mailchimp.com/3.0/lists/list1/members/'.md5('jane@example.com'), $this->calls[0]['url'], 'Mailchimp identifies a member by the hash of the lowercase address.');
        self::assertSame(['email_address' => 'Jane@Example.com', 'status_if_new' => 'pending', 'merge_fields' => ['FNAME' => 'Jane', 'LNAME' => 'Doe']], $this->calls[0]['body']);
        self::assertSame('Jane@Example.com is pending in the audience.', $result->message);
    }

    public function testWithoutDoubleOptInANewMemberIsSubscribedRightAway(): void
    {
        $this->integration()->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1', 'double_opt_in' => false]));

        self::assertIsArray($this->calls[0]['body']);
        self::assertSame('subscribed', $this->calls[0]['body']['status_if_new']);
    }

    public function testFieldsOfTheEditorsOwnBecomeMergeFields(): void
    {
        $this->integration()->execute($this->request(['email' => 'jane@example.com', 'company' => 'Acme', 'phone' => '0470', 'empty' => ''], ['audience' => 'list1']));

        self::assertIsArray($this->calls[0]['body']);
        self::assertSame(['COMPANY' => 'Acme', 'PHONE' => '0470'], $this->calls[0]['body']['merge_fields']);
    }

    public function testTagsAreAddedToTheMember(): void
    {
        $this->integration()->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1', 'tags' => 'website, contact , ']));

        self::assertCount(2, $this->calls);
        self::assertSame('POST', $this->calls[1]['method']);
        self::assertStringEndsWith('/tags', $this->calls[1]['url']);
        self::assertSame(['tags' => [['name' => 'website', 'status' => 'active'], ['name' => 'contact', 'status' => 'active']]], $this->calls[1]['body']);
    }

    public function testTagsAreRenderedOneByOneAfterSplittingOnCommas(): void
    {
        $submission = new Submission(new Form('download', 'Download'), 'nl_BE', [
            new SubmittedValue('topics', 'Topics', 'choice', ['sales', 'support'], 'Sales, Support'),
            new SubmittedValue('company', 'Company', 'text', 'Acme, Inc.', 'Acme, Inc.'),
            new SubmittedValue('course', 'Course', 'text', '', ''),
        ]);
        $submission->setContext(['download_name' => 'PN/TS checklist']);

        $this->integration()->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1', 'tags' => 'website, {{ course }}, course_{{ course }}, my_tag_{{ locale }}, download: {{ context.download_name }}, topic: {{ topics }}, {{ company }}, Website, '.str_repeat('x', 120)], $submission));

        self::assertSame([
            'website',
            'course_',
            'my_tag_nl_BE',
            'download: PN/TS checklist',
            'topic: sales',
            'topic: support',
            'Acme, Inc.',
            str_repeat('x', 100),
        ], array_column(\is_array($this->calls[1]['body']) && \is_array($this->calls[1]['body']['tags'] ?? null) ? $this->calls[1]['body']['tags'] : [], 'name'), 'An answer with a comma stays one tag; an empty tag is dropped, a partly empty one kept; no doubles; at most 100 characters.');
    }

    public function testTheLanguageOfTheSubmissionCanBeSetOnTheMember(): void
    {
        foreach (['nl_BE' => 'nl', 'fr-CA' => 'fr_CA', 'pt_PT' => 'pt_PT', 'pt_BR' => 'pt', 'nb' => 'no', 'de' => 'de'] as $locale => $language) {
            $this->calls = [];
            $this->integration()->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1', 'set_language' => true], new Submission(new Form('newsletter', 'Newsletter'), $locale, [])));

            self::assertSame($language, $this->sentMember()['language'] ?? null, $locale);
        }

        $this->calls = [];
        $this->integration()->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1']));
        self::assertArrayNotHasKey('language', $this->sentMember(), 'Off by default.');
    }

    public function testAnEmptyAnswerNeverWipesAMergeField(): void
    {
        $this->integration()->execute($this->request(['email' => 'jane@example.com', 'first_name' => '  ', 'company' => null, 'interests' => [], 'MMERGE9' => ''], ['audience' => 'list1'], modes: ['MMERGE9' => 'append']));

        self::assertArrayNotHasKey('merge_fields', $this->sentMember());
        self::assertCount(1, $this->calls, 'Nothing to merge: the member is not even read.');
    }

    public function testOverwriteDoesNotReadTheMember(): void
    {
        $this->integration()->execute($this->request(['email' => 'jane@example.com', 'company' => 'Acme'], ['audience' => 'list1'], modes: ['company' => 'overwrite']));

        self::assertCount(1, $this->calls);
        self::assertSame(['COMPANY' => 'Acme'], $this->sentMember()['merge_fields']);
    }

    public function testOnlyWhenEmptyKeepsWhatTheMemberHas(): void
    {
        $this->integration(respond: self::member(['COMPANY' => 'Old Co', 'CITY' => '']))->execute($this->request(
            ['email' => 'jane@example.com', 'company' => 'Acme', 'city' => 'Ghent', 'first_name' => 'Jane'],
            ['audience' => 'list1'],
            modes: ['company' => 'if_empty', 'city' => 'if_empty'],
        ));

        self::assertSame('GET', $this->calls[0]['method']);
        self::assertStringEndsWith('/lists/list1/members/'.md5('jane@example.com').'?fields=merge_fields', $this->calls[0]['url']);
        self::assertSame(['CITY' => 'Ghent', 'FNAME' => 'Jane'], $this->sentMember()['merge_fields']);
    }

    public function testANewMemberHasNothingToKeep(): void
    {
        $this->integration(respond: self::member(null))->execute($this->request(['email' => 'jane@example.com', 'company' => 'Acme', 'MMERGE9' => 'Checklist'], ['audience' => 'list1'], modes: ['company' => 'if_empty', 'MMERGE9' => 'append']));

        self::assertSame(['COMPANY' => 'Acme', 'MMERGE9' => 'Checklist'], $this->sentMember()['merge_fields']);
    }

    public function testAppendAddsToTheListOnceAndMovesARepeatToTheEnd(): void
    {
        $this->integration(respond: self::member(['MMERGE9' => 'Brochure, checklist, Price list']))->execute($this->request(['email' => 'jane@example.com', 'MMERGE9' => 'Checklist, Webinar'], ['audience' => 'list1'], modes: ['MMERGE9' => 'append']));

        self::assertSame(['MMERGE9' => 'Brochure, Price list, Checklist, Webinar'], $this->sentMember()['merge_fields']);
    }

    public function testAppendingTheSameValueAgainChangesNothing(): void
    {
        $this->integration(respond: self::member(['MMERGE9' => 'Brochure, Checklist']))->execute($this->request(['email' => 'jane@example.com', 'MMERGE9' => 'checklist'], ['audience' => 'list1'], modes: ['MMERGE9' => 'append']));

        self::assertSame(['MMERGE9' => 'Brochure, checklist'], $this->sentMember()['merge_fields'], 'A retry is safe.');
    }

    public function testAppendDropsTheOldestValuesWhenTheFieldIsFull(): void
    {
        $old = implode(', ', array_map(static fn (int $index): string => 'download-'.str_pad((string) $index, 20, '0', \STR_PAD_LEFT), range(1, 10)));
        $this->integration(respond: self::member(['MMERGE9' => $old]))->execute($this->request(['email' => 'jane@example.com', 'MMERGE9' => 'newest'], ['audience' => 'list1'], modes: ['MMERGE9' => 'append']));

        $sent = $this->sentMember()['merge_fields'];
        self::assertIsArray($sent);
        self::assertIsString($sent['MMERGE9']);
        self::assertLessThanOrEqual(255, mb_strlen($sent['MMERGE9']));
        self::assertStringEndsWith(', newest', $sent['MMERGE9']);
        self::assertStringNotContainsString('download-'.str_pad('1', 20, '0', \STR_PAD_LEFT), $sent['MMERGE9'], 'The oldest went first.');
        self::assertStringContainsString('download-'.str_pad('10', 20, '0', \STR_PAD_LEFT), $sent['MMERGE9']);
    }

    public function testTheActionOffersTheModesButNotForTheEmailAddress(): void
    {
        $action = $this->integration()->getActions()[0];

        self::assertSame(['overwrite', 'if_empty', 'append'], array_map(static fn ($mode): string => $mode->key, $action->mappingModes));
        self::assertFalse($action->field('email')?->hasMode);
        self::assertTrue($action->field('first_name')?->hasMode);
    }

    public function testTheApiKeyIsSentAsBasicAuthAndChoosesTheDataCenter(): void
    {
        $this->integration('abc123-eu7')->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1']));

        self::assertStringStartsWith('https://eu7.api.mailchimp.com/3.0/', $this->calls[0]['url']);
        self::assertSame('Basic '.base64_encode('sulu:abc123-eu7'), $this->calls[0]['auth']);
    }

    public function testARefusalCarriesMailchimpsExplanation(): void
    {
        $this->expectException(IntegrationException::class);
        $this->expectExceptionMessage('Mailchimp refused (400): jane@fake looks fake or invalid, please enter a real email address.');

        $this->integration(status: 400, body: '{"title":"Invalid Resource","detail":"jane@fake looks fake or invalid, please enter a real email address."}')
            ->execute($this->request(['email' => 'jane@fake'], ['audience' => 'list1']));
    }

    public function testOnlyAFailureThatMayPassLaterIsRetryable(): void
    {
        foreach ([400 => false, 404 => false, 429 => true, 500 => true, 503 => true] as $status => $retryable) {
            try {
                $this->integration(status: $status, body: '{"title":"Error"}')->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1']));
                self::fail('A refusal has to fail.');
            } catch (IntegrationException $exception) {
                self::assertSame($retryable, $exception->retryable, 'HTTP '.$status);
            }
        }
    }

    public function testTheStatusSaysWhetherAnApiKeyIsConfigured(): void
    {
        $ready = $this->integration()->getStatus();
        self::assertTrue($ready->isReady());
        self::assertSame(['eekes_form_builder_mailchimp.status.data_center' => 'us21'], $ready->details);

        $missing = (new MailchimpIntegration(new MailchimpClient(new MockHttpClient(), null), 'MAILCHIMP_API_KEY'))->getStatus();
        self::assertFalse($missing->isReady());
        self::assertSame('eekes_form_builder_mailchimp.status.not_configured', $missing->message);
        self::assertCount(1, $missing->requirements);
        self::assertFalse($missing->requirements[0]->met);
        self::assertSame('eekes_form_builder.requirement.set_env', $missing->requirements[0]->hint);
        self::assertSame(['%env%' => 'MAILCHIMP_API_KEY'], $missing->requirements[0]->parameters, 'It names the variable the project uses.');

        $wrongFormat = $this->integration('no-data-center')->getStatus();
        self::assertFalse($wrongFormat->isReady(), 'A key without its data center cannot be used.');
        self::assertSame([true, false], array_map(static fn ($requirement): bool => $requirement->met, $wrongFormat->requirements));
        self::assertSame('eekes_form_builder_mailchimp.status.key_format_wrong', $wrongFormat->requirements[1]->hint);
        self::assertStringNotContainsString('no-data-center', json_encode($wrongFormat, \JSON_THROW_ON_ERROR), 'The key itself is never shown.');
    }

    public function testTheConnectionTestAsksWhoseKeyItIs(): void
    {
        $status = $this->integration(body: '{"account_name":"Acme","email":"info@acme.example"}')->testConnection();

        self::assertTrue($status->isReady());
        self::assertSame(['eekes_form_builder_mailchimp.status.account' => 'Acme', 'eekes_form_builder_mailchimp.status.email' => 'info@acme.example'], $status->details);
        self::assertSame('GET', $this->calls[0]['method']);
        self::assertSame('https://us21.api.mailchimp.com/3.0/?fields=account_name,email', $this->calls[0]['url']);
        self::assertFalse($this->integration()->testSendsData());

        self::assertFalse($this->integration(null)->testConnection()->isReady(), 'Without a key nothing is asked.');
        self::assertCount(1, $this->calls);

        $this->expectException(IntegrationException::class);
        $this->integration(status: 401, body: '{"title":"API Key Invalid"}')->testConnection();
    }

    public function testWithoutAnApiKeyNothingIsCalled(): void
    {
        try {
            $this->integration(null)->execute($this->request(['email' => 'jane@example.com'], ['audience' => 'list1']));
            self::fail('An unconfigured integration has to fail.');
        } catch (IntegrationException $exception) {
            self::assertStringContainsString('Mailchimp is not configured', $exception->getMessage());
        }

        self::assertSame([], $this->calls);
    }

    public function testTheAudiencesOfTheAccountAreTheChoices(): void
    {
        $options = $this->integration(body: '{"lists":[{"id":"a1","name":"Newsletter"},{"id":"b2","name":"Customers"}]}')->getOptions('subscribe', 'audience');

        self::assertSame([['value' => 'a1', 'label' => 'Newsletter'], ['value' => 'b2', 'label' => 'Customers']], $options);
        self::assertSame('https://us21.api.mailchimp.com/3.0/lists?count=1000&fields=lists.id,lists.name', $this->calls[0]['url']);
    }

    public function testTheMergeFieldsOfTheAudienceAreOfferedAsFields(): void
    {
        $body = json_encode(['merge_fields' => [
            ['tag' => 'MMERGE8', 'name' => 'Telefoon', 'type' => 'text', 'required' => false, 'display_order' => 10, 'options' => ['size' => 25]],
            ['tag' => 'FNAME', 'name' => 'Voornaam', 'type' => 'text', 'required' => false, 'display_order' => 2, 'options' => []],
            ['tag' => 'COMPANY', 'name' => 'Company', 'type' => 'text', 'required' => true, 'display_order' => 5, 'options' => []],
            ['tag' => 'MMERGE6', 'name' => 'Address', 'type' => 'address', 'required' => false, 'display_order' => 6, 'options' => ['default_country' => 16]],
            ['tag' => 'SIZE', 'name' => 'Shirt size', 'type' => 'dropdown', 'required' => false, 'display_order' => 7, 'options' => ['choices' => ['S', 'M', 'L']]],
            ['tag' => 'BIRTHDAY', 'name' => 'Birthday', 'type' => 'birthday', 'required' => false, 'display_order' => 8, 'options' => ['date_format' => 'MM/DD']],
            ['tag' => 'EMPLOYEES', 'name' => '', 'type' => 'number', 'required' => false, 'display_order' => 9, 'options' => []],
        ]], \JSON_THROW_ON_ERROR);

        $fields = $this->integration(body: $body)->getDynamicFields('subscribe', ['audience' => 'list 1']);

        self::assertSame('GET', $this->calls[0]['method']);
        self::assertStringStartsWith('https://us21.api.mailchimp.com/3.0/lists/list%201/merge-fields?count=1000&fields=', $this->calls[0]['url']);
        self::assertSame(['COMPANY', 'SIZE', 'BIRTHDAY', 'EMPLOYEES', 'MMERGE8'], array_map(static fn ($field): string => $field->key, $fields), 'In Mailchimp\'s order, without FNAME (declared) and the address (not supported).');
        self::assertSame(['Company', 'Shirt size', 'Birthday', 'EMPLOYEES', 'Telefoon'], array_map(static fn ($field): string => $field->label, $fields), 'The name the account gave it, or the tag.');
        self::assertTrue($fields[0]->required);
        self::assertSame('S, M, L', $fields[1]->help);
        self::assertSame('MM/DD', $fields[2]->help);
        self::assertSame('number', $fields[3]->type);
        self::assertNull($fields[4]->help);
    }

    public function testWithoutAnAudienceNoMergeFieldsAreAskedFor(): void
    {
        self::assertSame([], $this->integration()->getDynamicFields('subscribe', []));
        self::assertSame([], $this->integration()->getDynamicFields('subscribe', ['audience' => '']));
        self::assertSame([], $this->integration()->getDynamicFields('unknown', ['audience' => 'list1']));
        self::assertSame([], $this->calls);
    }

    public function testAMappedMergeFieldIsSentByItsTag(): void
    {
        $this->integration()->execute($this->request(['email' => 'jane@example.com', 'MMERGE8' => '0470 12 34 56'], ['audience' => 'list1']));

        self::assertIsArray($this->calls[0]['body']);
        self::assertSame(['MMERGE8' => '0470 12 34 56'], $this->calls[0]['body']['merge_fields']);
    }

    public function testTheActionNeedsAnEmailAndAnAudience(): void
    {
        $action = $this->integration()->getActions()[0];

        self::assertTrue($action->field('email')?->required);
        self::assertTrue($action->setting('audience')?->required);
        self::assertTrue($action->setting('audience')->dynamicOptions);
        self::assertTrue($action->allowCustomFields);
    }

    /**
     * @param null|\Closure(string, string): ?MockResponse $respond answers a call itself, by method and URL
     */
    private function integration(?string $apiKey = 'abc123-us21', int $status = 200, string $body = '{"id":"m1","status":"pending"}', ?\Closure $respond = null): MailchimpIntegration
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($status, $body, $respond): MockResponse {
            $headers = \is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            $authorization = \is_array($headers['authorization'] ?? null) ? $headers['authorization'][0] ?? null : null;

            $this->calls[] = [
                'method' => $method,
                'url' => $url,
                'body' => \is_string($options['body'] ?? null) && $options['body'] !== '' ? json_decode($options['body'], true) : null,
                'auth' => \is_string($authorization) ? substr($authorization, \strlen('Authorization: ')) : null,
            ];

            return ($respond !== null ? $respond($method, $url) : null) ?? new MockResponse($body, ['http_code' => $status]);
        });

        return new MailchimpIntegration(new MailchimpClient($client, $apiKey));
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $settings
     * @param array<string, string> $modes
     */
    private function request(array $values, array $settings, ?Submission $submission = null, array $modes = []): IntegrationRequest
    {
        return new IntegrationRequest('subscribe', $values, $settings, $submission ?? new Submission(new Form('newsletter', 'Newsletter'), 'en', []), 'Newsletter', $modes);
    }

    /**
     * Answers the lookup of the member with these merge fields, or 404 for null.
     *
     * @param null|array<string, string> $mergeFields
     *
     * @return \Closure(string, string): ?MockResponse
     */
    private static function member(?array $mergeFields): \Closure
    {
        return static fn (string $method, string $url): ?MockResponse => $method === 'GET' && str_contains($url, '/members/')
            ? ($mergeFields === null
                ? new MockResponse('{"status":404,"title":"Resource Not Found"}', ['http_code' => 404])
                : new MockResponse((string) json_encode(['merge_fields' => $mergeFields])))
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function sentMember(): array
    {
        foreach ($this->calls as $call) {
            if ($call['method'] === 'PUT' && \is_array($call['body'])) {
                $member = [];

                foreach ($call['body'] as $key => $value) {
                    $member[(string) $key] = $value;
                }

                return $member;
            }
        }

        self::fail('No member was sent.');
    }
}
