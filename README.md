# Cloudflare Purge

Comprehensive Cloudflare CDN cache purging directly from your Drupal site.

## Table of Contents

- [Introduction](#introduction)
- [Features](#features)
- [What is purged and when](#what-is-purged-and-when)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [Permissions](#permissions)
- [Drush Commands](#drush-commands)
- [Security](#security)
- [Troubleshooting](#troubleshooting)
- [Upgrading](#upgrading)
- [Maintainers](#maintainers)

## Introduction

This module provides integration with Cloudflare's API to purge cached content from your Drupal site. It uses Guzzle HTTP client (included in Drupal core) instead of cURL for all API calls, making it secure and reliable.

### When to Use This Module

Use this module when you need to purge Cloudflare cache and:

- You're using Cloudflare through a [Certified Cloudflare Hosting Partner](https://www.cloudflare.com/partners) but don't have direct access to the Cloudflare dashboard
- You need a simple, lightweight solution without additional dependencies
- You want command-line control via Drush commands
- You can't use the full Purge module ecosystem
- You want automatic cache invalidation when Drupal content changes

## Features

- **Purge Everything** - Clear all cached content with confirmation dialog
- **Purge by URL** - Clear one or more specific URLs (sent in batches of 100)
- **Purge by Cache Tag** - Clear content by cache tags (all plans)
- **Purge by Prefix** - Clear all content under URL prefixes (all plans)
- **Purge by Hostname** - Clear all content for specific hostnames (all plans)
- **Automatic Cache Tag Purging** - Automatically purge Cloudflare when Drupal cache tags are invalidated
- **Queue-Based Processing** - Queue purge requests for batch processing during cron
- **Purge History** - View recent purge operations from the admin UI
- **Bearer Token Authentication** - Modern, secure API authentication (recommended)
- **Legacy API Key Authentication** - Support for Email + API Key method
- **Key Module Integration** - Secure credential storage with the Key module (optional)
- **Database Storage** - Quick setup with plain text in the database
- **Settings.php Override** - Store credentials securely in settings.php for production
- **Smart Detection** - Automatically detects existing configuration on upgrade
- **Drush Commands** - Command-line cache purging for all operations
- **Credential Validation** - Forms disabled until credentials are configured
- **CSRF Protection** - Built-in security for all routes
- **Permissions System** - Granular access control
- **Free Tier Compatible** - Works with Cloudflare's free plan
- **Responsive UI** - Modern two-column layout with Cloudflare branding

## What is purged and when

Nothing is purged automatically until you tick **Enable automatic cache tag
purging**. Then, when Drupal invalidates cache tags, the module sends the tags
of the selected entity types to Cloudflare. If you turn off **Emit only
purgeable tags in the Cache-Tag header**, it sends every invalidated tag.

- **Queue off (default):** tags are purged during the request. After a
  connection error, a timeout, a server error or a rate limit, the tags that
  were not purged are kept, and cron purges them through the queue.
- **Queue on:** tags are collected in a list without duplicates. Cron moves
  them into queue items of up to 100 tags and purges them.
- **Refused token:** the error is logged and the purge is not retried.

In the queue:

- A connection error, a timeout or a server error stops the run after one
  request. The item moves to the end of the queue and keeps all its attempts.
- A rate limit stops the run and keeps the item.
- A refused token drops the item at once.
- Any other failure is tried once in each cron run. The item is dropped after
  the fourth attempt.
- A queued item is also dropped when a later "Purge Everything" already covers
  it, or when it is older than the age limit you turned on.

The queue settings **Discard queued items older than the configured TTL** and
**Maximum queue item age (seconds)** show only when the queue is on. If the
first one was saved as on, it still applies after you turn the queue off.

Manual purges are not queued or retried. **Purge entire zone when all caches
are flushed** is a separate setting and is off by default.

## Requirements

- **Drupal**: 10, 11 or 12
- **PHP**: 8.1 or higher
- **Cloudflare Account**: Free tier or higher
- **Cloudflare API Access**: Zone ID and either:
  - Bearer Token with Cache Purge permission (recommended), OR
  - Global API Key + Account Email

### Optional

- **[Key Module](https://www.drupal.org/project/key)** - For stronger credential security (recommended for production)
- **Paid Cloudflare Plan** - For higher rate limits on tag, prefix, and hostname purging (optional)

## Installation

Install as you would normally install a contributed Drupal module. Visit the 
[Drupal.org documentation](https://www.drupal.org/docs/extending-drupal/installing-modules) 
for further information.

```bash
composer require drupal/cloudflare_purge
drush en cloudflare_purge
```

## Configuration

### Via Web Interface

1. Navigate to **Administration** » **Configuration** » **Cloudflare Purge**  
   (`/admin/config/cloudflare-purge/credentials`)

2. **Choose Authentication Method:**

   - **Bearer Token** (recommended) - Modern API Token authentication
   - **Legacy API Key/Email** - Email + Global API Key method

3. **Choose Storage Method:**

   - **In the database (plain text)** - Stored in Drupal configuration
   - **Key module** - Shown when the Key module is enabled

4. Enter your credentials based on your selections

5. Save configuration

#### Authentication: Bearer Token (Recommended)

This is the most secure method with granular permissions.

1. Select **"Bearer Token"** as your authentication method
2. Choose your storage method
3. Enter your **Zone ID**
4. Enter your **API token** (or select its key if you use the Key module).
   Once saved, the token and the Global API key are never shown again on the
   form; leave the field blank to keep the saved value.
5. Save configuration

**Creating a Bearer Token:**

1. Log into your Cloudflare dashboard
2. Go to **Profile** » **API Tokens**
3. Click **Create Token**
4. Create a custom token
5. Set permissions:
   - **Zone** » **Cache Purge** » **Purge**
6. Select your specific zone(s)
7. Click **Continue to summary** » **Create Token**
8. Copy the token (you won't see it again!)

#### Authentication: Legacy API Key

Less secure, grants full account access. Use only if Bearer Token is not available.

1. Select **"Legacy API Key/Email"** as your authentication method
2. Choose your storage method
3. Enter your **Zone ID**
4. Enter your **Email** (Cloudflare account email)
5. Enter your **API Key** (Global API Key)
6. Save configuration

#### Storage: Key Module (Recommended)

For production environments, use the Key module to store credentials outside the database:

1. Install and enable the [Key module](https://www.drupal.org/project/key):
   ```bash
   composer require drupal/key
   drush en key
   ```

2. Create keys for your credentials:
   - Navigate to **Configuration** » **System** » **Keys** (`/admin/config/system/keys`)
   - Create a key for Zone ID
   - Create a key for Bearer Token (or Email/API Key for legacy)
   - Recommended key provider: "Configuration" for development, "File" for production

3. In Cloudflare Purge settings:
   - Select **"Key module"** as storage method
   - Select your keys from the dropdown menus
   - Save configuration

#### Storage: In the Database

For development or quick setup:

1. Select **"In the database (plain text)"** as storage method
2. Enter credentials directly in the text fields
3. Save configuration

**Note:** Plain text credentials are stored in Drupal's configuration system (database). For production, use either the Key module or a settings.php override.

**Finding Your Credentials:**

- **Zone ID**: Found in your Cloudflare dashboard under the domain overview page (right sidebar). It's a 32-character hexadecimal string.
- **Global API Key**: Profile » API Tokens » View Global API Key

### Via settings.php (Recommended for Production)

For stronger security, store credentials in `settings.php`. When a **complete set** of credentials is detected in settings.php, the configuration form will be automatically disabled.

**Important:** You must provide a complete set of credentials:
- Bearer Token method: `zone_id` + `bearer_token`
- Legacy method: `zone_id` + `email` + `authorization`

Partial credentials will trigger a warning but allow form configuration.

#### Bearer Token (Recommended)

```php
$settings['cloudflare_purge_credentials'] = [
  'zone_id' => 'your-zone-id-here',
  'bearer_token' => 'your-bearer-token-here',
];
```

#### Legacy API Key

```php
$settings['cloudflare_purge_credentials'] = [
  'zone_id' => 'your-zone-id-here',
  'email' => 'your-email@example.com',
  'authorization' => 'your-global-api-key-here',
];
```

#### Environment-Specific Configuration

```php
// Load from environment variables
if (isset($_ENV['CLOUDFLARE_ZONE_ID'])) {
  $settings['cloudflare_purge_credentials'] = [
    'zone_id' => $_ENV['CLOUDFLARE_ZONE_ID'],
    'bearer_token' => $_ENV['CLOUDFLARE_BEARER_TOKEN'],
  ];
}
```

**Benefits of settings.php:**
- Credentials never stored in database
- Not exported with configuration
- Perfect for multi-environment workflows (dev/staging/production)
- Highest security level

### Relay mode (hosting providers)

Some hosting providers keep the Cloudflare zone and token themselves and run a
small relay next to each site. In relay mode this site holds no Cloudflare
credentials at all: every purge is handed to the relay over a local Unix
socket, and the relay decides whether and how to call Cloudflare.

Relay mode is on only when both of these are true:

1. The **Cloudflare Purge Relay** submodule (`cloudflare_purge_relay`) is
   enabled.
2. `settings.php` sets the relay socket to an absolute path with no scheme:

```php
$settings['cloudflare_purge_relay_socket'] = '/run/your-host/edge.sock';
```

A relative path, an empty value, or any value containing `://` keeps relay
mode off, and the normal credential checks apply.

In relay mode:

- The credentials form and the status report show "Relay mode" instead of a
  missing-credentials warning.
- No zone ID, token, API key, email or authentication header leaves the site.
  The relay receives one JSON object per purge:
  `{"v":1,"kind":"urls|hostnames|tags|prefixes|everything","items":[...]}`
  (at most 100 items and 16384 bytes, 2 second deadline).
- "accepted" from the relay is a successful purge. "refused" is a failure that
  the queue is not asked to retry. "busy", a socket error or a timeout is a
  failure that the queue retries.
- Log lines name a reason word only, never URLs or tags.

Relay mode needs a relay from your hosting provider. Without one, leave the
submodule disabled.

### Auto-Purge Settings (Optional)

Navigate to **Configuration** » **Cloudflare Purge** » **Auto-Purge Settings**  
(`/admin/config/cloudflare-purge/settings`)

Configure automatic cache purging when Drupal cache tags are invalidated:

- **Enable automatic cache tag purging** - Purge Cloudflare when content changes
- **Entity types** - Select which entities trigger automatic purges (node, taxonomy_term, media, etc.)
- **Use queue for automatic purging** - Recommended for high-traffic sites
- **Tag prefix** - Add prefix for multi-site setups sharing a Cloudflare zone
- **Rate limiting** - Limit requests per minute to avoid API limits
- **Detailed logging** - Enable for debugging

**Note:** Free tier has rate limits of 5 requests/minute for tag-based purging. Consider using queue processing for high-traffic sites.

## Usage

### Web Interface

Navigate to **Configuration** » **Cloudflare Purge**:

| Menu Item | Path | Description |
|-----------|------|-------------|
| Credentials | `/admin/config/cloudflare-purge/credentials` | Configure API credentials |
| Auto-Purge Settings | `/admin/config/cloudflare-purge/settings` | Configure automatic purging |
| Purge by URL | `/admin/config/cloudflare-purge/purge-url` | Purge URLs (sent in batches of 100) |
| Purge by Cache Tag | `/admin/config/cloudflare-purge/purge-tag` | Purge by cache tags (all plans) |
| Purge by Prefix | `/admin/config/cloudflare-purge/purge-prefix` | Purge by URL prefix (all plans) |
| Purge by Hostname | `/admin/config/cloudflare-purge/purge-hostname` | Purge by hostname (all plans) |
| Purge Everything | `/admin/config/cloudflare-purge/purge-everything` | Clear entire cache |
| Queued Tags | `/admin/config/cloudflare-purge/queued-tags` | See tags waiting for cron |
| Purge History | `/admin/config/cloudflare-purge/history` | View recent operations |
| Plans & Limits | `/admin/config/cloudflare-purge/limits` | Cloudflare limits by plan, with sources |

**Note:** Purge forms display a warning and the submit button is disabled until credentials are configured. Configure credentials first, then purge operations will be available.

### Purge History

The **Purge History** page lists recent purge operations read from the Drupal log:

- It requires the core **Database Logging** (`dblog`) module. Without it, the page explains that logging must be enabled.
- Successful operations are recorded only when **detailed logging** is enabled in Auto-Purge Settings; errors are always logged.
- The number of entries shown is configurable via **Purge history entries to display** in Auto-Purge Settings (default 100, max 1000). Entries themselves are stored and pruned by the Database Logging module.
- A **Clear history** action (requires *Administer Cloudflare Purge*) deletes only this module's log entries, leaving other Drupal log messages untouched.

## Permissions

Navigate to **Administration** » **People** » **Permissions** to configure:

| Permission | Machine Name | Description |
|------------|--------------|-------------|
| Administer Cloudflare Purge | `administer cloudflare purge` | Configure credentials and settings |
| Perform manual Cloudflare purge operations | `cloudflare purge` | Purge by URL, tag, prefix, hostname |
| Purge entire Cloudflare cache | `cloudflare purge everything` | Clear all cached content |
| View Cloudflare purge history | `view cloudflare purge history` | View recent purge operations |

"Administer Cloudflare Purge" and "Purge entire Cloudflare cache" are marked as
restricted. "Queued Tags" opens with "Administer Cloudflare Purge" or "Perform
manual Cloudflare purge operations".

## Drush Commands

The `drush` commands in this file need Drush 12.5 or 13. Without it, use the
Cloudflare Purge pages, Extend, `/update.php` and the Performance page.

The five purge commands exit with code 0 when everything was purged. They exit
with code 1 when credentials are missing, the input is not valid, or all or part
of the purge failed. A deploy script that stops on errors will stop there.
`cloudflare:status` only reports.

### Purge All Cache

```bash
# Full command
drush cloudflare:purge-all

# Aliases
drush cf-purge-all
drush cfpa
```

Purges all cached content from Cloudflare.

### Purge by URL

```bash
# Single URL
drush cloudflare:purge-url https://example.com/page

# Multiple URLs (space-separated)
drush cf-purge-url https://example.com/a https://example.com/b

# Multiple URLs (comma-separated)
drush cfpu "https://example.com/a,https://example.com/b"
```

Purges specific URLs from Cloudflare cache, in batches of 100.

### Purge by Cache Tag (All Plans)

```bash
# Single tag
drush cloudflare:purge-tags node:123

# Multiple tags (space-separated)
drush cf-purge-tags node:123 taxonomy_term:45

# Multiple tags (comma-separated)
drush cfpt "product-1,product-2,product-3"
```

Purges content by cache tags, in batches of 100.

### Purge by Prefix (All Plans)

```bash
# Single prefix
drush cloudflare:purge-prefixes https://example.com/blog/

# Multiple prefixes
drush cf-purge-prefixes "https://example.com/products/,https://example.com/images/"

# Short alias
drush cfpp https://example.com/blog/
```

Purges all content under URL prefixes, in batches of 100.

### Purge by Hostname (All Plans)

```bash
# Single hostname
drush cloudflare:purge-hostnames www.example.com

# Multiple hostnames
drush cf-purge-hosts "cdn.example.com,images.example.com"

# Short alias
drush cfph cdn.example.com
```

Purges all content for specific hostnames, in batches of 100.

### Check Status

```bash
drush cloudflare:status
drush cf-status
drush cfs
```

Shows configuration status and whether credentials are configured.

**Example Output:**

```bash
$ drush cloudflare:purge-url https://example.com/node/1
 [success] Successfully purged 1 of 1 URL(s).

$ drush cloudflare:status
 [success] Cloudflare credentials are configured.

$ drush cloudflare:purge-tags node:123 node-456
 [success] Successfully purged 2 of 2 tag(s).
```

**Drush without credentials:**

```bash
$ drush cloudflare:purge-all
 [error] Cloudflare credentials are not configured.
 [notice] Configure credentials at: /admin/config/cloudflare-purge/credentials
 [notice] Or run: drush cloudflare:status
```

## Security

This module implements several security measures:

- **CSRF Token Protection**: All purge routes use Drupal's built-in CSRF token validation
- **Confirmation Form**: "Purge Everything" requires explicit confirmation
- **Credential Validation**: Forms disabled until credentials are configured
- **Permission-Based Access**: Granular permission system controls who can purge cache
- **Guzzle HTTP Client**: Uses Drupal's secure HTTP client (Guzzle) instead of cURL
- **Settings.php Override**: Credentials can be stored outside the database
- **Key Module Integration**: Optional secure credential storage
- **Bearer Token Support**: Modern authentication with limited scope permissions
- **Input Validation**: URL, tag, prefix, and hostname validation prevents malformed requests
- **Zone ID Validation**: Validates 32-character hexadecimal format
- **Error Logging**: Failed API calls are logged to watchdog for debugging
- **Rate Limit Detection**: Detects and reports rate limit errors
- **Clean Uninstall**: Configuration deleted on module uninstall

## Troubleshooting

### "Cloudflare credentials are not configured" Error

**Problem:** Credentials are not configured or are empty.

**Solution:** 
1. Verify Zone ID and either Bearer Token or Email/API Key are entered in the configuration form
2. If using `settings.php`, verify you have a complete set of credentials
3. Check that field names match exactly: `zone_id`, `email`, `authorization`, or `bearer_token`

### Form Submit Button is Disabled

**Problem:** Cannot click the purge button.

**Solution:**
1. Configure credentials at `/admin/config/cloudflare-purge/credentials`
2. Save valid credentials
3. Button will be enabled once credentials are saved

### Incomplete Credentials Warning

**Problem:** Warning message about incomplete credentials in settings.php.

**Solution:**
You have partial credentials in `settings.php` but not a complete set. Either:

1. **Complete the configuration in settings.php:**
   - Bearer Token: Add both `zone_id` AND `bearer_token`
   - Legacy: Add `zone_id`, `email`, AND `authorization`

2. **Remove partial configuration from settings.php:**
   - Use the web form instead
   - Form will remain enabled until settings.php has a complete set

### Key Module Not Showing

**Problem:** "Key module" storage option not available.

**Solution:**
1. Install the Key module:
   ```bash
   composer require drupal/key
   drush en key
   ```
2. Clear cache: `drush cr`
3. Refresh the configuration form

### API Call Fails (Check Drupal Log)

**Problem:** HTTP request to Cloudflare API failed.

**Solution:**
1. Check Recent Log Messages: **Administration** » **Reports** » **Recent log messages**
2. Look for entries from `cloudflare_purge` channel
3. Common issues:
   - Invalid Zone ID (must be 32-character hex string)
   - Incorrect API credentials
   - Bearer Token missing **Cache Purge** permission
   - Rate limit exceeded

Error messages name the status and Cloudflare's message, or the type of the
error. White space around a credential is ignored. White space or a control
character inside the token, email or key is refused, so enter the value again.

### Tag/Prefix/Hostname Purging Fails

**Problem:** Purge by tag, prefix, or hostname returns an error.

**Solution:**
1. Check you haven't exceeded rate limits (Free: 5 requests/minute)
2. Verify the format is correct:
   - Tags: No spaces, colon-style (e.g., `node:123`)
   - Prefixes: A host and path (e.g., `example.com/blog/`); a scheme such
     as `https://` is removed
   - Hostnames: No protocol (e.g., `cdn.example.com`)

### Auto-Purge Not Working

**Problem:** Content changes don't trigger Cloudflare purge.

**Solution:**
1. Verify auto-purge is enabled at `/admin/config/cloudflare-purge/settings`
2. Check entity types are selected
3. Free tier has rate limits (5 requests/minute) - use queue processing
4. If using queue, ensure cron is running: `drush cron`
5. Enable detailed logging to debug

### Rate Limits

Cloudflare enforces rate limits on purge requests (tag/prefix/hostname/purge everything):

| Plan | Requests | Bucket Size | Max Ops/Request |
|------|----------|-------------|-----------------|
| Free | 5/minute | 25 | 100 |
| Pro | 5/second | 25 | 100 |
| Business | 10/second | 50 | 100 |
| Enterprise | 50/second | 500 | 100 |

**Note:** As of April 3, 2025, Cloudflare made all purge methods available on all plans including Free. See [Cloudflare's changelog](https://developers.cloudflare.com/cache/changelog/).

**Important:** Rate limits are subject to change. For the latest information, see [Cloudflare's official documentation](https://developers.cloudflare.com/cache/how-to/purge-cache/#availability-and-limits). *(Last verified: June 14, 2026, against Cloudflare docs last updated April 16, 2026.)*

If you exceed the rate limit, wait and try again.

**Module Rate Limiting Note:** The module counts its own requests with Drupal's State API, which is stored in the site's database. Web servers that share one database share the counter. Requests sent at the same moment can go slightly over the limit.

### Bearer Token Permissions

Ensure your Bearer Token has the correct permission:

1. Log into Cloudflare dashboard
2. Go to **Profile** » **API Tokens**
3. Find your token and click **Edit**
4. Verify: **Zone** » **Cache Purge** » **Purge** is enabled
5. Verify the token is applied to your specific zone

## Upgrading

Back up the site and update the module. Then run the database updates at
`/update.php` and clear the caches on the Performance page, or run `drush updb`
and `drush cr` with Drush 12.5 or 13.

Coming from 3.1.8 or earlier, check these changes:

- The Drush purge commands now exit with code 1 when a purge fails. Before,
  they exited with 0. Check deploy scripts that run them.
- With the queue off, tags that could not be purged for a passing reason are
  now kept for cron.
- A Cloudflare or network outage no longer uses up the queue retries. During an
  outage, new cache tags wait on the Queued Tags page. Cron adds them to the
  queue after Cloudflare answers again, or after six hours
  while the queue has fewer than 100 items. They do not wait when the age limit
  for queue items is on.
- Error messages are clearer and shorter.

## Cloudflare API Limits

| Limit Type | Value |
|------------|-------|
| URLs per request | 100 |
| Cache tags per request | 100 |
| Prefixes per request | 100 |
| Hostnames per request | 100 |
| URLs per request (Enterprise) | 500 |
| Tag/prefix/hostname rate (Free tier) | 5 requests/minute |
| Tag/prefix/hostname rate (Pro / Business / Enterprise) | 5 / 10 / 50 requests/second |

Per-request limits are 100 operations for cache-tag, prefix and hostname purges
on all plans. Single-file URL purges allow 100 URLs per request on Free, Pro and
Business, and 500 per request on Enterprise. The module automatically batches
larger requests on every entry point (UI, Drush, and auto-purge).

The request rates above apply to tag, prefix, hostname and purge-everything
requests. Single-file URL purges use separate, higher per-second thresholds
(Free 800, Pro/Business 1500, Enterprise 3000 URLs/second).

See [Cloudflare's purge limits](https://developers.cloudflare.com/cache/how-to/purge-cache/) for the authoritative, current values.
*(Last verified: June 14, 2026, against Cloudflare docs last updated April 16, 2026.)*

## API Documentation

For more information about Cloudflare's Purge Cache API:

- [**Cloudflare Purge Availability & Limits**](https://developers.cloudflare.com/cache/how-to/purge-cache/#availability-and-limits) - Current rate limits by plan
- [Cloudflare API: Purge Cache](https://developers.cloudflare.com/api/operations/zone-purge)
- [Getting Started with Cloudflare API](https://developers.cloudflare.com/fundamentals/api/)
- [Cache Purge Documentation](https://developers.cloudflare.com/cache/how-to/purge-cache/)

## Maintainers

- **Alaa Haddad** - [alaahaddad](https://www.drupal.org/u/flashwebcenter)
  - Website: [alaahaddad.com](https://www.alaahaddad.com)
  - Company: [Flash Web Center](https://www.flashwebcenter.com)

## Supporting Organizations

- [Flash Web Center](https://www.flashwebcenter.com)
- [Drupal Care](https://www.drupalcare.com)

## Project Links

- **Project Page**: https://www.drupal.org/project/cloudflare_purge
- **Issue Queue**: https://www.drupal.org/project/issues/cloudflare_purge
- **Git Repository**: https://git.drupalcode.org/project/cloudflare_purge

## Legal Disclaimer

This module has **not** been built, maintained, or supported by Cloudflare, Inc.

This is an independent open-source project with no official association with Cloudflare, Inc. The module uses Cloudflare's public API under their terms of service.

Cloudflare® is a registered trademark of Cloudflare, Inc.

## License

This project is licensed under the GNU General Public License v2.0 or later.

## Icons

The icons in `images/icons/` are Google Material Symbols (Apache-2.0, GPL-compatible), drawings unchanged, viewBox tightened to the painted edge.
