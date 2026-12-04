# Mailchimp for the Sulu Form Builder

Subscribes form submissions to a Mailchimp audience, from a flow in the **Integrations** tab of a form
built with the [Sulu Form Builder](https://sulu.eekes.be/sulu-form-builder-bundle). Every subscription
shows up in the run log of the submission and can be retried from the admin.

## What's inside

- [**Subscribe to an audience**](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#using-it): picked from the account, with double opt-in and tags per flow.
- [**Merge fields**](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#merge-fields-of-the-audience): first name, last name and phone, plus the merge fields of the chosen audience, loaded from Mailchimp so editors pick them instead of typing tags.
- [**Tags with placeholders**](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#tags): `download: {{ context.download_name }}`, `lang_{{ locale }}`, a tag per chosen option.
- [**How a value is written**](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#how-a-value-is-written): per merge field overwrite, only when empty, or add to a list; an empty answer never wipes a value.
- [**The member's language**](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#the-members-language): set from the language of the submission.
- [**Only with consent**](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#only-with-consent): subscribe only visitors who ticked a "Keep me informed" box.
- [**Errors and retries**](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#errors-and-retries): subscribers are created or updated by e-mail address, so a retry never creates a duplicate.

## Documentation

[Installation](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#installation), [configuration](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp#configuration-reference) and how integrations work: **[sulu.eekes.be/sulu-form-builder-bundle/mailchimp](https://sulu.eekes.be/sulu-form-builder-bundle/mailchimp)**.

## License

MIT
