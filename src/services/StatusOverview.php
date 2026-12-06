<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Throwable;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;

/**
 * The status tab and the dashboard widget: how reporting is going, worked out from the settings and the push state
 * the agent already keeps. It sends nothing and reads no environment value beyond what the settings resolve.
 */
class StatusOverview
{
    public const NORMAL = 'normal';

    public const WAITING = 'waiting';

    public const INCOMPLETE = 'incomplete';

    public const FAILING = 'failing';

    public const CLOCK = 'clock';

    public const UNREACHABLE = 'unreachable';

    public const UNREADABLE = 'unreadable';

    private const SEVERITIES = [
        self::NORMAL => 'resolved',
        self::WAITING => 'low',
        self::INCOMPLETE => 'medium',
        self::FAILING => 'critical',
        self::CLOCK => 'critical',
        self::UNREACHABLE => 'medium',
        self::UNREADABLE => 'medium',
    ];

    private const INTERVALS = [
        900 => 'Every 15 minutes',
        1800 => 'Every 30 minutes',
        3600 => 'Every hour',
        21600 => 'Every 6 hours',
        43200 => 'Every 12 hours',
        86400 => 'Every 24 hours',
    ];

    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly PushStateReader $pushState,
        private readonly AgentLog $log,
    ) {
    }

    /**
     * @return array{
     *     state: string,
     *     severity: string,
     *     title: Message,
     *     summary: ?Message,
     *     fix: ?Message,
     *     finishStep: ?int,
     *     host: ?string,
     *     lastAttempt: ?array{at: int, succeeded: bool, label: Message},
     *     lastSuccess: ?int,
     *     nextDue: ?int,
     *     failures: int,
     *     interval: Message,
     *     webTrigger: bool,
     *     fingerprint: ?string,
     *     warningsLogged: bool,
     *     attempts: list<array{at: int, succeeded: bool, label: Message}>,
     * }
     */
    public function run(): array
    {
        try {
            return $this->overview(AgentSettings::from($this->agent->settings()));
        } catch (Throwable) {
            return $this->unreadable();
        }
    }

    public static function intervalLabel(int $seconds): Message
    {
        return isset(self::INTERVALS[$seconds]) ? new Message(self::INTERVALS[$seconds]) : new Message('Every {seconds} seconds', ['seconds' => $seconds]);
    }

    public static function attemptLabel(Attempt $attempt): Message
    {
        $status = ['status' => (int) $attempt->statusCode];

        return match ($attempt->outcome) {
            PushOutcome::Sent => new Message('Accepted'),
            PushOutcome::SuccessNotRecorded => new Message('Accepted, but the push state could not be saved'),
            PushOutcome::Rejected => new Message('Refused by the dashboard ({status})', $status),
            PushOutcome::Redirected => new Message('Redirected by the dashboard ({status}), not followed', $status),
            PushOutcome::ClockSkew => new Message('Refused ({status}): the server clock is out', $status),
            PushOutcome::TransportFailed => new Message('Could not reach the dashboard'),
            PushOutcome::BadSettings => new Message('Not sent: set-up incomplete'),
            PushOutcome::ReportFailed => new Message('Not sent: the report could not be built'),
            PushOutcome::BodyTooLarge => new Message('Not sent: the report is over 256 KB'),
            PushOutcome::StateNotRecorded => new Message('Not delivered, and the push state could not be saved'),
            default => new Message('Not sent: the push failed ({code})', ['code' => $attempt->outcome->value]),
        };
    }

    /**
     * @return array{state: string, severity: string, title: Message, summary: ?Message, fix: ?Message, finishStep: ?int, host: ?string, lastAttempt: ?array{at: int, succeeded: bool, label: Message}, lastSuccess: ?int, nextDue: ?int, failures: int, interval: Message, webTrigger: bool, fingerprint: ?string, warningsLogged: bool, attempts: list<array{at: int, succeeded: bool, label: Message}>}
     */
    private function overview(AgentSettings $settings): array
    {
        $attempts = $this->pushState->recentAttempts();
        $lastAttempt = $this->pushState->lastAttempt();
        $failures = $this->pushState->failures();
        $host = is_string($settings->dashboardUrl) ? strtolower((string) parse_url($settings->dashboardUrl, PHP_URL_HOST)) : null;
        $fingerprint = $settings->keyPair instanceof KeyPair ? $settings->keyPair->keyId()->value : null;
        $pushInterval = $settings->pushIntervalOrDefault();
        [$state, $summary, $fix] = $this->state($settings, $attempts[0] ?? null, $lastAttempt, $host, $fingerprint);
        $listed = array_map(fn (Attempt $attempt): array => ['at' => $attempt->at, 'succeeded' => $attempt->succeeded(), 'label' => self::attemptLabel($attempt)], $attempts);

        return [
            'state' => $state,
            'severity' => self::SEVERITIES[$state],
            'title' => self::title($state),
            'summary' => $summary,
            'fix' => $fix,
            'finishStep' => $state === self::INCOMPLETE ? self::finishStep($settings) : null,
            'host' => $host,
            'lastAttempt' => $listed[0] ?? null,
            'lastSuccess' => $this->pushState->lastSuccess(),
            'nextDue' => $lastAttempt === null ? null : $lastAttempt + PushGate::wait($pushInterval, $failures),
            'failures' => $failures,
            'interval' => self::intervalLabel($pushInterval),
            'webTrigger' => $settings->webTrigger !== false,
            'fingerprint' => $fingerprint,
            'warningsLogged' => $this->log->writesWarnings(),
            'attempts' => $listed,
        ];
    }

    /**
     * @return array{string, ?Message, ?Message}
     */
    private function state(AgentSettings $settings, ?Attempt $latest, ?int $lastAttempt, ?string $host, ?string $fingerprint): array
    {
        $problems = $settings->problems();

        if ($problems !== []) {
            return [self::INCOMPLETE, self::incomplete($problems), null];
        }

        $hostParam = ['host' => (string) $host];

        if ($latest === null) {
            return $lastAttempt === null || $this->pushState->lastSuccess() === $lastAttempt
                ? [$lastAttempt === null ? self::WAITING : self::NORMAL, new Message($lastAttempt === null ? 'Connected to {host}. No report has been sent yet.' : 'Connected to {host}.', $hostParam), null]
                : [self::FAILING, new Message('The last report was not delivered.'), new Message('Send a report now to see the reason.')];
        }

        if ($latest->succeeded()) {
            return [self::NORMAL, new Message('Connected to {host}.', $hostParam), null];
        }

        // The last attempt found set-up incomplete, which it no longer is, so its reason no longer applies.
        if ($latest->outcome === PushOutcome::BadSettings) {
            return [self::WAITING, new Message('Connected to {host}. Set-up is complete, so the next report goes out when it is due.', $hostParam), null];
        }

        return match ($latest->outcome) {
            PushOutcome::ClockSkew => [self::CLOCK, new Message('This server\'s clock is more than 5 minutes out, so the dashboard refuses its reports.'), new Message('Turn on time synchronisation, or ask the host to.')],
            PushOutcome::TransportFailed => [self::UNREACHABLE, new Message('The last attempt could not reach {host} within {timeout} seconds.', [...$hostParam, 'timeout' => $settings->timeoutOrDefault()]), new Message('Check that the server allows outbound HTTPS to {host}.', $hostParam)],
            default => [self::FAILING, ...self::failure($latest, (string) $fingerprint)],
        };
    }

    /**
     * @return array{Message, Message}
     */
    private static function failure(Attempt $latest, string $fingerprint): array
    {
        $status = (int) $latest->statusCode;

        if ($latest->outcome === PushOutcome::Rejected && $status === 401) {
            return [
                new Message('The dashboard refused the last report (401). It does not recognise this site\'s key, so the site will soon show as not reporting there too.'),
                new Message('Check that the site in the dashboard has the public key with fingerprint {fingerprint}. If the key was replaced, add the new public key there.', ['fingerprint' => $fingerprint]),
            ];
        }

        if ($latest->outcome === PushOutcome::Rejected) {
            return [
                new Message('The dashboard answered {status} to the last report.', ['status' => $status]),
                new Message($status >= 500 ? 'The dashboard had a problem of its own. The next attempt may work; if it keeps failing, check the dashboard.' : 'Check the dashboard address and that this site has been added there.'),
            ];
        }

        if ($latest->outcome === PushOutcome::Redirected) {
            return [
                new Message('The dashboard answered {status}, a redirect, which is never followed.', ['status' => $status]),
                new Message('Use the dashboard\'s final https address.'),
            ];
        }

        return [
            new Message('The last report was not sent.'),
            new Message("Craft's log has a watchkeeper warning with the reason code {code}.", ['code' => $latest->outcome->value]),
        ];
    }

    /**
     * @param array<string, SettingProblem> $problems
     */
    private static function incomplete(array $problems): Message
    {
        $name = (string) array_key_first($problems);
        $problem = $problems[$name] ?? SettingProblem::Invalid;

        return match (true) {
            $name === 'dashboardUrl' && $problem === SettingProblem::Missing => new Message('No dashboard is set for this environment, so nothing is sent.'),
            $name === 'privateKey' && $problem === SettingProblem::Missing => new Message('The private key variable is empty in this environment, so nothing is sent.'),
            $name === 'privateKey' => new Message('The private key variable does not hold a valid key, so nothing is sent.'),
            default => new Message('The {name} setting is not valid, so nothing is sent.', ['name' => $name]),
        };
    }

    private static function finishStep(AgentSettings $settings): ?int
    {
        $problems = $settings->problems();

        return match (true) {
            isset($problems['dashboardUrl']) => 1,
            isset($problems['privateKey']) => 2,
            default => null,
        };
    }

    private static function title(string $state): Message
    {
        return new Message(match ($state) {
            self::NORMAL => 'Reporting normally',
            self::WAITING => 'Waiting for the first report',
            self::INCOMPLETE => 'Set-up incomplete',
            self::CLOCK => 'Server clock is out',
            self::UNREACHABLE => 'Can\'t reach the dashboard',
            self::UNREADABLE => 'Status unavailable',
            default => 'Not reporting',
        });
    }

    /**
     * @return array{state: string, severity: string, title: Message, summary: ?Message, fix: ?Message, finishStep: ?int, host: ?string, lastAttempt: null, lastSuccess: null, nextDue: null, failures: int, interval: Message, webTrigger: bool, fingerprint: null, warningsLogged: bool, attempts: list<array{at: int, succeeded: bool, label: Message}>}
     */
    private function unreadable(): array
    {
        return [
            'state' => self::UNREADABLE,
            'severity' => self::SEVERITIES[self::UNREADABLE],
            'title' => self::title(self::UNREADABLE),
            'summary' => new Message('The settings or the push state cannot be read.'),
            'fix' => new Message('Run php craft watchkeeper/status for details.'),
            'finishStep' => null,
            'host' => null,
            'lastAttempt' => null,
            'lastSuccess' => null,
            'nextDue' => null,
            'failures' => 0,
            'interval' => self::intervalLabel(AgentSettings::DEFAULT_PUSH_INTERVAL),
            'webTrigger' => AgentSettings::DEFAULT_WEB_TRIGGER,
            'fingerprint' => null,
            'warningsLogged' => false,
            'attempts' => [],
        ];
    }
}
