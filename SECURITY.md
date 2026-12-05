# Security policy

This policy covers the Watchkeeper Craft CMS plugin (`watchkeeperhq/craft-watchkeeper`).

## Supported versions

| Version | Supported |
| --- | --- |
| 1.x | Yes |

Fixes are released as patch versions of the latest 1.x release.

## Reporting a vulnerability

Please report vulnerabilities privately, never in a public issue, pull request or discussion.

Use GitHub's private reporting: on this repository's **Security** tab, choose **Report a vulnerability**. Include what you found, the version, the steps to reproduce it and what an attacker could do with it.

We will acknowledge your report, keep you informed while we work on a fix, and credit you in the release notes unless you would rather not be named. Please give us a reasonable time to release a fix before you publish anything.

## What is in scope

- anything that lets the plugin write to the site, run code, or be reached by someone who is not a control panel admin
- a way for the private key, environment values, content, users or file paths to leave the site
- weaknesses in how reports are signed or sent, such as certificate checks, redirects or the dashboard URL

Problems in Craft CMS itself, in other plugins or in your server's configuration are out of scope here; report those to their maintainers.
