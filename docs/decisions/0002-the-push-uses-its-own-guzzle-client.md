# 2. The push uses its own Guzzle client

Accepted, October 2026.

## Context

Craft offers `Craft::createGuzzleClient()`, which merges the site's `config/guzzle.php`. That file can turn off certificate checks, follow redirects, keep a cookie jar, add debug output that records the signed request, add query parameters or install handlers and middleware. Any of these would weaken the one outbound request the agent makes, or send the signed request somewhere other than the dashboard.

## Decision

`GuzzleHttpTransport` builds a plain `GuzzleHttp\Client` from the Guzzle that Craft already bundles, with every relevant option fixed: its own `HandlerStack`, `verify` on, `cookies` off, `debug` off, `allow_redirects` off, `http_errors` off, `decode_content` off, the agent's `timeout` for connecting and for the whole request, and a sink that discards the response body. Only Craft's `httpProxy` general setting is passed through.

## Consequences

- `config/guzzle.php` has no effect on the push. A site that needs a proxy sets `httpProxy`.
- Redirects are failures (`redirected`), and only a `202` counts as success.
- No new dependency is added: Guzzle comes with Craft.
- Craft's own update check is a different request and still uses the site's client settings (see decision 9).
