<?php

declare(strict_types=1);

namespace Edict\Auth;

use Edict\Auth\OAuth\SecurityEventRejected;
use Edict\Clock;
use Edict\Mail\SecurityNotice;

/**
 * Acts on what Google's Cross-Account Protection reports about a Google account
 * that signs in here. Whenever the login may be in someone else's hands, its
 * account's sessions end. Google itself refuses a disabled account, so Edict
 * needs no block of its own, and Edict keeps no Google tokens that could be
 * revoked. Everything else is only logged.
 */
final readonly class SecurityEvents
{
    public const SESSIONS_REVOKED = 'https://schemas.openid.net/secevent/risc/event-type/sessions-revoked';
    public const TOKENS_REVOKED = 'https://schemas.openid.net/secevent/oauth/event-type/tokens-revoked';
    public const ACCOUNT_DISABLED = 'https://schemas.openid.net/secevent/risc/event-type/account-disabled';
    private const KEEP_IDS = 30 * 86_400;
    private const PREFIX = 'https://schemas.openid.net/secevent/';

    public function __construct(private \PDO $pdo, private Accounts $accounts, private SecurityNotice $notices, private Clock $clock) {}

    /**
     * @param array<mixed> $claims a verified token's claims
     *
     * @return list<string> what happened, one line per event, for the log
     *
     * @throws SecurityEventRejected if the token has no ID or no events
     */
    public function handle(array $claims): array
    {
        $jti = $claims['jti'] ?? null;
        $events = $claims['events'] ?? null;
        if (!is_string($jti) || $jti === '' || strlen($jti) > 256 || !is_array($events) || $events === []) {
            throw new SecurityEventRejected('no event ID or no events');
        }

        $seen = $this->pdo->prepare('SELECT 1 FROM security_event WHERE jti = ?');
        $seen->execute([$jti]);
        if ($seen->fetchColumn() !== false) {
            return ['already handled'];
        }

        $done = [];
        foreach ($events as $type => $event) {
            $done[] = $this->apply((string) $type, is_array($event) ? $event : []);
        }

        // Recorded after acting, so an event that failed halfway is acted on when Google sends it again.
        $now = $this->clock->now();
        $this->pdo->prepare('DELETE FROM security_event WHERE received_at < to_timestamp(?)')->execute([$now - self::KEEP_IDS]);
        $this->pdo->prepare('INSERT INTO security_event (jti, received_at) VALUES (?, to_timestamp(?)) ON CONFLICT DO NOTHING')->execute([$jti, $now]);

        return $done;
    }

    /**
     * @param array<mixed> $event
     */
    private function apply(string $type, array $event): string
    {
        $name = str_starts_with($type, self::PREFIX) ? substr($type, strrpos($type, '/') + 1) : 'unknown event';
        $reason = is_string($event['reason'] ?? null) ? $event['reason'] : '';
        $what = match ($type) {
            self::SESSIONS_REVOKED => 'signed out everywhere',
            self::TOKENS_REVOKED => "withdrew Edict's access",
            self::ACCOUNT_DISABLED => $reason === 'hijacking' ? 'was disabled as hijacked' : 'was disabled',
            default => null,
        };
        if ($what === null) {
            return "$name: nothing to do";
        }

        $subject = $event['subject'] ?? null;
        $sub = is_array($subject) && ($subject['subject_type'] ?? null) === 'iss-sub' ? ($subject['sub'] ?? null) : null;
        if (!is_string($sub) || $sub === '') {
            return "$name: no Google account named";
        }

        $owner = $this->accounts->endSessions('google', $sub);
        if ($owner === 'admin') {
            $this->notices->record("Google reports that the admin's Google account $what, so every admin session ended");
        }

        return $name . ($reason === '' ? '' : " ($reason)") . ': ' . match ($owner) {
            'unknown' => 'not a Google login here, nothing to do',
            'reader' => "a reader's sessions ended",
            'admin' => 'every admin session ended',
        };
    }
}
