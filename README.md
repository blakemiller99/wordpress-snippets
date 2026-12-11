# WordPress snippets

WordPress code snippets by Blake Miller, shared as they are.

## Snippets

### [Gravity Forms: Stripe fee and net amount](gravity-forms/gravity-forms-stripe-fees.php)

Saves the actual Stripe processing fee and the net amount to each paid entry, so you can see, filter and export them alongside the rest of the entry.

- Looks up the fee after payment through WP-Cron, so checkout isn't slowed down.
- Retries if Stripe hasn't made the fee available yet.
- Uses the Stripe Add-On's existing connection, so you don't add any API keys.
- Backfills existing entries with WP-CLI, as a dry run unless you add `--apply`.

**Requires** Gravity Forms and the Gravity Forms Stripe Add-On. WP-CLI is needed only for the backfill.

**Limits**

- One form.
- One-time payments only, not subscriptions.
- Currencies with two decimal places.
- Refunds and disputes don't change the saved values.

**Setup**

1. Add two Number fields to your form, "Stripe Fee" and "Net Amount", with Visibility set to "Administrative".
2. Add the file's code to your site, in a small custom plugin or a code snippets plugin (leave out the opening `<?php` if the plugin adds its own).
3. Set the form ID and the two field IDs, either in the file or in `wp-config.php`:

   ```php
   define( 'MITO_GFSF_FORM_ID', 3 );
   define( 'MITO_GFSF_FEE_FIELD_ID', 20 );
   define( 'MITO_GFSF_NET_FIELD_ID', 21 );
   ```

4. To fill in existing entries, run `wp gf-stripe-fees backfill`, check the table, then run it again with `--apply`.

Test it on a staging site first.

## License

[GPL-2.0-or-later](LICENSE). No warranty.

Not affiliated with or endorsed by Gravity Forms or Stripe.
