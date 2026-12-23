# Vendic_AdminPasswordPolicy

This module adds additional rules for admin passwords. On top of Magento's own rules (minimum length, letters and digits), a new or changed admin password must meet these criteria:

- Password does not contain the first name, last name, username or email of the user. Names and usernames shorter than 3 characters are not checked.
- Password does not contain a forbidden word. The default words are `admin`, `password`, `qwerty`, `qwerty123`, `12345`, `123456` and `123456789`; you can change the list in the configuration.
- Password has at least one lowercase letter.
- Password has at least one uppercase letter.
- Password has at least one special character.

The rules apply whenever an admin password is set or changed through the admin user model: creating or editing a user, My Account and the reset password form. Saves that leave the password alone (a password reset request, a role change, a login) are not checked, so existing users with an older password keep working until they change it. The command line installers (`setup:install`, `admin:user:create`) keep Magento's own rules only.

Magento decides once per user model instance whether a save sets a password, when it builds the validation rules for the first save. Like Magento's own password rules, the policy is therefore skipped when code saves profile data and then a new password on the same instance. Use a fresh user model for each independent save.

A password that breaks the policy fails Magento's own validation with a `Magento\Framework\Validator\Exception`. Each broken rule adds its own message to that exception; how many of them the admin shows depends on the form. Earlier versions threw `Vendic\AdminPasswordPolicy\Exception\InvalidPasswordException`: that class still exists but is no longer thrown, so code that catches it should catch `Magento\Framework\Validator\Exception` instead.

### Adding rules

Additional rules implement `Vendic\AdminPasswordPolicy\Rules\RuleInterface` and are added through `di.xml` to the `rules` constructor argument of `Vendic\AdminPasswordPolicy\Plugin\ValidatePassword`. They apply on top of the built-in rules, which are in the separate `defaultRules` argument. An item in `rules` with the key of a built-in rule (`does_not_contain`, `does_not_have_first_name`, `does_not_have_last_name`, `does_not_have_username`, `does_not_have_email`, `has_lowercase`, `has_uppercase`, `has_special_character`) replaces that rule.

```xml
<type name="Vendic\AdminPasswordPolicy\Plugin\ValidatePassword">
    <arguments>
        <argument name="rules" xsi:type="array">
            <item name="my_rule" xsi:type="object">Vendor\Module\Rules\MyRule</item>
        </argument>
    </arguments>
</type>
```

Use a global `etc/di.xml`. Like any `di.xml` argument, a `rules` array set in an area file such as `etc/adminhtml/di.xml` replaces the global `rules` array in that area: the built-in rules stay, but in the admin only the rules from the area files apply on top of them.

## Installation

```bash
composer require vendic/magento2-admin-password-policy
```

## Configuration

Go to **Stores > Configuration > Advanced > Admin > Password Policy** (default scope only).

| Setting | Default | Description |
| --- | --- | --- |
| Disable Inactive Admin Users | Yes | Runs the daily cron job that disables inactive admin users, see below. |
| Report Only | No | The cron job only logs which admin users it would disable. |
| Days Without Login Before Disabling | 90 | How long an admin user may go without logging in. |
| Also Disable Users Who Never Logged In | No | The cron job also disables admin users that never logged in, counting from the date the account was created. |
| Inactive Admin Users Whitelist | (none) | Admin users that are never disabled for inactivity, such as integration or emergency accounts. |
| Forbidden Words | see above | Words an admin password may not contain (case insensitive). |

## Disabling inactive admin users

The cron job `vendic_disable_inactive_users` runs every day at midnight and disables every active admin user that has not logged in for the configured number of days. It is on by default, as in earlier versions; turn off **Disable Inactive Admin Users** to stop it.

A user that never logged in has no last login date, so by default the job leaves it alone. With **Also Disable Users Who Never Logged In** on, such a user counts from the date it was created and is disabled once that is longer ago than the configured number of days. The job:

- skips the users on the whitelist;
- never disables the last member of the protected group of admin users, see below;
- logs the usernames it disables, or in **Report Only** mode the usernames it would disable, to `var/log/system.log`;
- revokes the admin API tokens of the users it disables, see below.

Turn on **Report Only** to see who would be disabled, for example before you turn on **Also Disable Users Who Never Logged In** or lower the number of days.

### Upgrading from 1.0.x

Unless you change the new settings, the cron job behaves as in 1.0.x: it runs every night, disables the admin users that have not logged in for 90 days, except the whitelisted ones, and leaves users that never logged in alone. Nothing needs to be configured after the upgrade. What is new:

- it never disables the last member of the protected group, see below, so it can keep one admin user active that 1.0.x would have disabled;
- it logs the users it disables;
- a **Report Only** mode;
- it can be turned off, and the number of days can be changed;
- the setting **Also Disable Users Who Never Logged In**, off by default;
- it revokes the admin API tokens of the users it disables.

### The protected group

When at least one active user has a role, the job always leaves at least one active admin user with a role. Of the active admin users, it protects the ones whose role has full access (an allow rule on `Magento_Backend::all`), or, when no active user has full access, the ones with any role. When the job would disable every member of this protected group, the most recently active member stays active and a warning is logged. This also holds when other active users remain, such as recent or whitelisted users without a role or with a restricted role. **Report Only** uses the same selection.

Users that never logged in only take part when **Also Disable Users Who Never Logged In** is on. When it is off, a protected user that never logged in is not a candidate and stays active, so the job does not need to keep anyone else; when it is on, "most recently active" means the last login, or the creation date for a user that never logged in.

If no active user has a role, all active users form the protected group, so the job still leaves one account active: the most recently active one. Magento does not let a user without a role sign in, so that account needs a role before it can be used.

The guarantee covers the role and the active status only. Other restrictions, such as an expired account or a locked user, can still stop that user from signing in.

The selection and the updates run in one short database transaction that locks the active admin users, and a user is only disabled if it is still active and still inactive at that point.

### Admin API tokens

Revoking the tokens is best effort. It runs after the users are disabled; a failure is logged as a warning and the job goes on with the next user. There is no automatic retry, and an interrupted run can leave the tokens of the remaining disabled users unrevoked. An admin user only gets a new token by logging in, and by default admin tokens expire after 60 minutes (JWT) or 4 hours (opaque tokens), shorter than any inactivity period (at least 1 day). So with the default lifetimes, a disabled user's tokens have already expired; revoking them matters when a store sets a longer lifetime.

### Recovering a disabled admin user

Another admin can enable the user again under **System > Permissions > All Users** (set **This account is** to *Active*). Without admin access, run `bin/magento admin:user:create` and enter the user's existing username and email when it asks: it sets a new password and makes the user active again.

```bash
bin/magento admin:user:create
```

Enabling a user does not reset its inactivity, so the next run disables it again. The user has to log in before the next run, or be added to the whitelist.

## Compatibility
- Magento Open Source 2.4.6 and later, with PHP 8.2, 8.3 or 8.4 as far as the Magento release supports it.
- The integration tests run on Magento Open Source 2.4.9 with PHP 8.4.
- [Mage-OS](https://mage-os.org/) is not verified.

## License
[MIT](https://github.com/Vendic/magento2-admin-password-policy/blob/main/LICENSE)

## Authors
- [Zaahed Yaqubi](https://vendic.nl/)
