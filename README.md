# Vendic_AdminPasswordPolicy

This module adds additional rules for admin passwords. On top of Magento's own rules (minimum length, letters and digits), a new or changed admin password must meet these criteria:

- Password does not contain the first name, last name, username or email of the user. Names and usernames shorter than 3 characters are not checked.
- Password does not contain a forbidden word. The default words are `admin`, `password`, `qwerty`, `qwerty123`, `12345`, `123456` and `123456789`; you can change the list in the configuration.
- Password has at least one lowercase letter.
- Password has at least one uppercase letter.
- Password has at least one special character.

The rules apply whenever an admin password is set or changed through the admin user model: creating or editing a user, My Account and the reset password form. Saves that leave the password alone (a password reset request, a role change, a login) are not checked, so existing users with an older password keep working until they change it. The command line installers (`setup:install`, `admin:user:create`) keep Magento's own rules only.

A password that breaks the policy is rejected with one message per broken rule, shown in the admin like Magento's own password messages. Code that saves admin users gets a `Magento\Framework\Validator\Exception`.

Additional rules implement `Vendic\AdminPasswordPolicy\Rules\RuleInterface` and are added through `di.xml` to the `rules` constructor argument of `Vendic\AdminPasswordPolicy\Plugin\ValidatePassword`. Use a global `etc/di.xml`: a rule added in `etc/adminhtml/di.xml` only applies to saves in the admin area.

## Installation

```bash
composer require vendic/magento2-admin-password-policy
```

## Configuration

Go to **Stores > Configuration > Advanced > Admin > Password Policy** (default scope only).

| Setting | Default | Description |
| --- | --- | --- |
| Disable Inactive Admin Users | No | Turns on the daily cron job that disables inactive admin users, see below. |
| Report Only | No | The cron job only logs which admin users it would disable. |
| Days Without Login Before Disabling | 90 | How long an admin user may go without logging in. |
| Inactive Admin Users Whitelist | (none) | Admin users that are never disabled for inactivity, such as integration or emergency accounts. |
| Forbidden Words | see above | Words an admin password may not contain (case insensitive). |

## Disabling inactive admin users

When **Disable Inactive Admin Users** is on, the cron job `vendic_disable_inactive_users` runs every day at midnight and disables every active admin user that has not logged in for the configured number of days. A user that never logged in counts from the date it was created. The job:

- skips the users on the whitelist;
- never disables the last active admin user: when every active admin user is inactive, the most recently active one stays active and a warning is logged;
- revokes the admin API tokens of the users it disables;
- logs the usernames it disables, or in **Report Only** mode the usernames it would disable, to `var/log/system.log`.

Turn on **Report Only** first to see who would be disabled.

Earlier versions always ran this job, with 90 days and no way to turn it off. It is now off by default: a store that relied on it has to turn it on.

### Recovering a disabled admin user

Another admin can enable the user again under **System > Permissions > All Users** (set **This account is** to *Active*). Without admin access, run `admin:user:create` with the user's existing username and email: it sets a new password and makes the user active again.

```bash
bin/magento admin:user:create --admin-user=<username> --admin-email=<email> --admin-password=<new password> --admin-firstname=<first name> --admin-lastname=<last name>
```

The user then has to log in within the configured number of days, or be added to the whitelist, to stay active.

## Compatibility
- Magento 2 or [Mage-OS](https://mage-os.org/) ^2.4.4

## License
[MIT](https://github.com/Vendic/magento2-admin-password-policy/blob/main/LICENSE)

## Authors
- [Zaahed Yaqubi](https://vendic.nl/)
