<?php

declare(strict_types=1);

namespace Eekes\Sulu\FormBuilderMailchimpBundle;

use Eekes\Sulu\FormBuilderBundle\Application\Integration\AsFormIntegration;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\DynamicFieldsIntegrationInterface;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationAction;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationException;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationRequest;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationRequirement;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationResult;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\IntegrationStatus;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\MappingMode;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\Setting;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\StatusAwareIntegrationInterface;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\TargetField;
use Eekes\Sulu\FormBuilderBundle\Application\Integration\TestableIntegrationInterface;
use Eekes\Sulu\FormBuilderBundle\Application\Notification\PlaceholderRenderer;

/**
 * Subscribes the visitor to a Mailchimp audience.
 *
 * The member is created or updated in one call (Mailchimp's "add or update"), so a visitor who
 * subscribes twice is not an error. With double opt-in a new member gets Mailchimp's
 * confirmation e-mail first; an existing member keeps their status either way, so nobody who
 * unsubscribed is silently subscribed again.
 *
 * The merge fields of the chosen audience are offered in the flow modal, so editors map MMERGE7
 * or COMPANY without typing the tag. Fields of the editor's own are sent as merge fields too, by
 * their name in upper case: a field "company" fills the merge tag COMPANY.
 *
 * An empty answer is never sent, so it can never wipe what Mailchimp already has. Per mapping the
 * editor picks how a value is written: overwrite (the default), only when the member has none
 * yet, or added to a comma separated list - the latter two read the member first. Tags may hold
 * placeholders, and the member's language can follow the language of the submission.
 */
#[AsFormIntegration(key: 'mailchimp', title: 'eekes_form_builder_mailchimp.title', icon: 'su-envelope')]
final readonly class MailchimpIntegration implements StatusAwareIntegrationInterface, TestableIntegrationInterface, DynamicFieldsIntegrationInterface
{
    public const string ACTION_SUBSCRIBE = 'subscribe';

    public const string MODE_OVERWRITE = 'overwrite';
    public const string MODE_IF_EMPTY = 'if_empty';
    public const string MODE_APPEND = 'append';

    private const array MERGE_FIELDS = ['first_name' => 'FNAME', 'last_name' => 'LNAME', 'phone' => 'PHONE'];

    /**
     * Mailchimp's limits: a text merge field holds 255 characters, a tag 100.
     */
    private const int MERGE_FIELD_LENGTH = 255;
    private const int TAG_LENGTH = 100;

    /**
     * The languages Mailchimp knows with a region; every other one is the language alone.
     */
    private const array REGIONAL_LANGUAGES = ['fr_CA', 'pt_PT', 'es_ES'];

    /**
     * Languages Mailchimp names differently.
     */
    private const array LANGUAGE_ALIASES = ['nb' => 'no', 'nn' => 'no'];

    /**
     * Merge field types that take more than one answer: an address is an object of street, city,
     * zip and country.
     */
    private const array UNSUPPORTED_TYPES = ['address'];

    /**
     * @param null|string $apiKeyEnv the environment variable the API key comes from
     */
    public function __construct(
        private MailchimpClient $client,
        private ?string $apiKeyEnv = null,
        private PlaceholderRenderer $placeholderRenderer = new PlaceholderRenderer(),
    ) {
    }

    public function getActions(): array
    {
        return [
            new IntegrationAction(
                key: self::ACTION_SUBSCRIBE,
                title: 'eekes_form_builder_mailchimp.subscribe',
                fields: [
                    new TargetField('email', 'eekes_form_builder_mailchimp.email', required: true, type: TargetField::TYPE_EMAIL, hasMode: false),
                    new TargetField('first_name', 'eekes_form_builder_mailchimp.first_name'),
                    new TargetField('last_name', 'eekes_form_builder_mailchimp.last_name'),
                    new TargetField('phone', 'eekes_form_builder_mailchimp.phone', type: TargetField::TYPE_PHONE),
                ],
                settings: [
                    new Setting('audience', 'eekes_form_builder_mailchimp.audience', Setting::TYPE_SELECT, required: true, dynamicOptions: true),
                    new Setting('double_opt_in', 'eekes_form_builder_mailchimp.double_opt_in', Setting::TYPE_CHECKBOX, help: 'eekes_form_builder_mailchimp.double_opt_in_help', default: true),
                    new Setting('tags', 'eekes_form_builder_mailchimp.tags', help: 'eekes_form_builder_mailchimp.tags_help'),
                    new Setting('set_language', 'eekes_form_builder_mailchimp.set_language', Setting::TYPE_CHECKBOX, help: 'eekes_form_builder_mailchimp.set_language_help', default: false),
                ],
                allowCustomFields: true,
                description: 'eekes_form_builder_mailchimp.subscribe_description',
                mappingModes: [
                    new MappingMode(self::MODE_OVERWRITE, 'eekes_form_builder_mailchimp.mode.overwrite'),
                    new MappingMode(self::MODE_IF_EMPTY, 'eekes_form_builder_mailchimp.mode.if_empty', 'eekes_form_builder_mailchimp.mode.if_empty_help'),
                    new MappingMode(self::MODE_APPEND, 'eekes_form_builder_mailchimp.mode.append', 'eekes_form_builder_mailchimp.mode.append_help'),
                ],
            ),
        ];
    }

    public function getOptions(string $action, string $setting): array
    {
        $response = $this->client->request('GET', 'lists?count=1000&fields=lists.id,lists.name');
        $options = [];

        foreach (\is_array($response['lists'] ?? null) ? $response['lists'] : [] as $list) {
            if (\is_array($list) && \is_string($list['id'] ?? null) && \is_string($list['name'] ?? null)) {
                $options[] = ['value' => $list['id'], 'label' => $list['name']];
            }
        }

        return $options;
    }

    /**
     * The merge fields of the audience, in the order Mailchimp shows them, without the ones the
     * action declares already (FNAME, LNAME, PHONE). Labels and hints are Mailchimp's own: the
     * name the account gave the field, its choices or its date format.
     */
    public function getDynamicFields(string $action, array $settings): array
    {
        $audience = \is_string($settings['audience'] ?? null) ? $settings['audience'] : '';

        if ($action !== self::ACTION_SUBSCRIBE || $audience === '') {
            return [];
        }

        $response = $this->client->request('GET', \sprintf(
            'lists/%s/merge-fields?count=1000&fields=merge_fields.tag,merge_fields.name,merge_fields.type,merge_fields.required,merge_fields.display_order,merge_fields.options',
            rawurlencode($audience),
        ));
        $mergeFields = array_filter(
            \is_array($response['merge_fields'] ?? null) ? $response['merge_fields'] : [],
            static fn (mixed $field): bool => \is_array($field) && \is_string($field['tag'] ?? null) && \is_string($field['type'] ?? null),
        );
        usort($mergeFields, static fn (array $a, array $b): int => self::int($a['display_order'] ?? null) <=> self::int($b['display_order'] ?? null));
        $fields = [];

        foreach ($mergeFields as $field) {
            $tag = $field['tag'];
            $type = $field['type'];

            if (\in_array($tag, self::MERGE_FIELDS, true) || \in_array($type, self::UNSUPPORTED_TYPES, true)) {
                continue;
            }

            $options = \is_array($field['options'] ?? null) ? $field['options'] : [];
            $fields[] = new TargetField(
                $tag,
                \is_string($field['name'] ?? null) && $field['name'] !== '' ? $field['name'] : $tag,
                ($field['required'] ?? false) === true,
                match ($type) {
                    'number' => TargetField::TYPE_NUMBER,
                    'phone' => TargetField::TYPE_PHONE,
                    default => TargetField::TYPE_TEXT,
                },
                self::hint($type, $options),
            );
        }

        return $fields;
    }

    /**
     * What a value has to look like, in Mailchimp's own terms so it needs no translation: the
     * choices of a dropdown or radio field, the format of a date or birthday.
     *
     * @param array<mixed> $options
     */
    private static function hint(string $type, array $options): ?string
    {
        if (\in_array($type, ['dropdown', 'radio'], true) && \is_array($options['choices'] ?? null)) {
            $choices = array_filter($options['choices'], 'is_string');

            return $choices !== [] ? implode(', ', $choices) : null;
        }

        if (\in_array($type, ['date', 'birthday'], true) && \is_string($options['date_format'] ?? null)) {
            return $options['date_format'];
        }

        return null;
    }

    private static function int(mixed $value): int
    {
        return \is_int($value) ? $value : \PHP_INT_MAX;
    }

    public function execute(IntegrationRequest $request): IntegrationResult
    {
        $email = $request->string('email') ?? throw new IntegrationException('There is no e-mail address to subscribe.');
        $audience = $request->stringSetting('audience') ?? throw new IntegrationException('No audience is selected.');
        $memberPath = \sprintf('lists/%s/members/%s', rawurlencode($audience), md5(mb_strtolower($email)));

        $member = [
            'email_address' => $email,
            'status_if_new' => $request->boolSetting('double_opt_in', true) ? 'pending' : 'subscribed',
        ];

        if ($request->boolSetting('set_language')) {
            $member['language'] = self::language($request->submission->locale);
        }

        $mergeFields = $this->mergeFields($request, $memberPath);

        if ($mergeFields !== []) {
            $member['merge_fields'] = $mergeFields;
        }

        $response = $this->client->request('PUT', $memberPath, $member);
        $tags = $this->tags($request);

        if ($tags !== []) {
            $this->client->request('POST', $memberPath.'/tags', [
                'tags' => array_map(static fn (string $tag): array => ['name' => $tag, 'status' => 'active'], $tags),
            ]);
        }

        $status = \is_string($response['status'] ?? null) ? $response['status'] : 'unknown';

        return IntegrationResult::success(
            \sprintf('%s is %s in the audience.', $email, $status),
            ['member' => $member, 'tags' => $tags],
            ['id' => $response['id'] ?? null, 'status' => $status],
        );
    }

    /**
     * The merge fields to send. An empty answer is left out, never sent as "": it would wipe
     * what the member already has. "Only when empty" and "add to the list" need what the member
     * has now, so the member is read first - only then, and once.
     *
     * @return array<string, string>
     */
    private function mergeFields(IntegrationRequest $request, string $memberPath): array
    {
        $fields = [];
        $modes = [];

        foreach (array_keys($request->values) as $key) {
            if ($key === 'email') {
                continue;
            }

            $text = $request->string($key);

            if ($text !== null) {
                $tag = self::MERGE_FIELDS[$key] ?? mb_strtoupper($key);
                $fields[$tag] = $text;
                $modes[$tag] = $request->mode($key, self::MODE_OVERWRITE);
            }
        }

        if (array_diff($modes, [self::MODE_OVERWRITE]) === []) {
            return $fields;
        }

        $current = $this->client->find($memberPath.'?fields=merge_fields');
        $existing = \is_array($current['merge_fields'] ?? null) ? $current['merge_fields'] : [];

        foreach ($fields as $tag => $text) {
            $now = \is_scalar($existing[$tag] ?? null) ? trim((string) $existing[$tag]) : '';

            if ($modes[$tag] === self::MODE_IF_EMPTY && $now !== '') {
                unset($fields[$tag]);
            } elseif ($modes[$tag] === self::MODE_APPEND) {
                $fields[$tag] = self::append($now, $text);
            }
        }

        return $fields;
    }

    /**
     * Adds values to a comma separated list: a value that is there already (in any case) moves
     * to the end instead of appearing twice, so running a flow again changes nothing. The oldest
     * values go when the list outgrows a text merge field.
     */
    private static function append(string $list, string $values): string
    {
        $items = self::splitList($list);

        foreach (self::splitList($values) as $value) {
            $items = array_values(array_filter($items, static fn (string $item): bool => mb_strtolower($item) !== mb_strtolower($value)));
            $items[] = $value;
        }

        while (\count($items) > 1 && mb_strlen(implode(', ', $items)) > self::MERGE_FIELD_LENGTH) {
            array_shift($items);
        }

        return mb_substr(implode(', ', $items), 0, self::MERGE_FIELD_LENGTH);
    }

    /**
     * @return list<string>
     */
    private static function splitList(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), static fn (string $item): bool => $item !== ''));
    }

    /**
     * The tags as the editor wrote them, split on commas before the placeholders are replaced:
     * an answer with a comma in it stays one tag. A placeholder of a field with several answers
     * gives a tag per answer, a tag that comes out empty is left out, one that comes out partly
     * empty ("course_") is sent as it is, and a tag is cut to Mailchimp's 100 characters.
     *
     * @return list<string>
     */
    private function tags(IntegrationRequest $request): array
    {
        $tags = [];

        foreach (explode(',', $request->stringSetting('tags') ?? '') as $template) {
            foreach ($this->placeholderRenderer->renderEach(trim($template), $request->submission) as $tag) {
                $tag = trim(mb_substr(trim((string) preg_replace('/\s+/', ' ', $tag)), 0, self::TAG_LENGTH));

                if ($tag !== '' && !\in_array(mb_strtolower($tag), array_map('mb_strtolower', $tags), true)) {
                    $tags[] = $tag;
                }
            }
        }

        return $tags;
    }

    /**
     * The language code Mailchimp expects for a locale: "nl" for nl_BE, "fr_CA" for fr-CA.
     */
    private static function language(string $locale): string
    {
        $locale = str_replace('-', '_', $locale);
        $parts = explode('_', $locale);
        $language = mb_strtolower($parts[0]);
        $regional = $language.'_'.mb_strtoupper($parts[1] ?? '');

        if (\in_array($regional, self::REGIONAL_LANGUAGES, true)) {
            return $regional;
        }

        return self::LANGUAGE_ALIASES[$language] ?? $language;
    }

    /**
     * Only what is configured: the key is checked against Mailchimp when a flow is set up and
     * the audiences are loaded.
     */
    public function getStatus(): IntegrationStatus
    {
        $dataCenter = $this->client->dataCenter();
        $hasKey = $this->client->hasApiKey();
        $requirements = [
            IntegrationRequirement::config('eekes_form_builder_mailchimp.status.api_key', $hasKey ? '***' : null, $this->apiKeyEnv, 'eekes_sulu_form_builder_mailchimp.api_key'),
        ];

        if ($hasKey) {
            $requirements[] = new IntegrationRequirement(
                'eekes_form_builder_mailchimp.status.key_format',
                $dataCenter !== null,
                $dataCenter !== null ? 'eekes_form_builder_mailchimp.status.key_format_ok' : 'eekes_form_builder_mailchimp.status.key_format_wrong',
                ['%data_center%' => $dataCenter ?? ''],
            );
        }

        return IntegrationStatus::fromRequirements(
            $requirements,
            'eekes_form_builder_mailchimp.status.configured',
            'eekes_form_builder_mailchimp.status.not_configured',
            $hasKey ? [] : ['eekes_form_builder_mailchimp.status.step_create_key'],
            $dataCenter !== null ? ['eekes_form_builder_mailchimp.status.data_center' => $dataCenter] : [],
        );
    }

    /**
     * Asks Mailchimp whose key it is, so a key of the wrong account is noticed too.
     */
    public function testConnection(): IntegrationStatus
    {
        $status = $this->getStatus();

        if (!$status->isReady()) {
            return $status;
        }

        $account = $this->client->request('GET', '?fields=account_name,email');
        $name = \is_string($account['account_name'] ?? null) ? $account['account_name'] : '?';

        return IntegrationStatus::ready('eekes_form_builder_mailchimp.status.test_passed', array_filter([
            'eekes_form_builder_mailchimp.status.account' => $name,
            'eekes_form_builder_mailchimp.status.email' => \is_string($account['email'] ?? null) ? $account['email'] : '',
        ]));
    }

    public function testSendsData(): bool
    {
        return false;
    }
}
