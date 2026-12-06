<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

enum PushOutcome: string
{
    case Sent = 'sent';
    case BadSettings = 'bad_settings';
    case ReportFailed = 'report_failed';
    case BodyTooLarge = 'body_too_large';
    case AttemptNotRecorded = 'attempt_not_recorded';
    case TransportFailed = 'transport_failed';
    case Redirected = 'redirected';
    case Rejected = 'rejected';
    case ClockSkew = 'clock_skew';
    case SuccessNotRecorded = 'success_not_recorded';
    case Failed = 'push_failed';
    case NotDue = 'not_due';
    case Busy = 'busy';
    case StateUnavailable = 'state_unavailable';
    case StateNotRecorded = 'state_not_recorded';
}
