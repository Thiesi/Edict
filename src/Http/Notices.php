<?php

declare(strict_types=1);

namespace Edict\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Messages shown after a redirect. The URL carries only a key, so a crafted link
 * cannot put arbitrary text on our pages.
 */
final class Notices
{
    private const TEXTS = [
        'cancelled' => 'Sign-in was cancelled.',
        'expired' => 'That sign-in attempt has expired. Please try again.',
        'provider-error' => 'The provider could not complete the sign-in. Please try again.',
        'throttled' => 'Too many failed attempts. Please try again later.',
        'welcome' => 'Welcome! Your account is ready. Please check the name below: it is shown publicly next to your comments.',
        'renamed' => 'Your name was changed.',
        'invalid-name' => 'Please enter a name of 1 to 64 characters.',
        'linked' => 'The login was added to your account.',
        'already' => 'That login already belongs to this account.',
        'taken' => 'That login already belongs to another account. To bring the two together, use “Combine with another account” below.',
        'combined' => 'Done: the two accounts are now one. Comments, likes and logins of both are here, under the name of the older account.',
        'combine-conflict' => 'Both accounts have a login with the same provider, so they can’t be combined. Remove that login from one of them first, or delete the account you no longer need.',
        'combine-admin' => 'The admin account can’t be combined with another account.',
        'unlinked' => 'The login was removed.',
        'not-linked' => 'That login isn’t on this account.',
        'last-login' => 'That is the only login of this account, so it can’t be removed.',
        'provider-in-use' => 'This account already has a login with that provider.',
        'admin-cli' => 'Change the admin’s logins in the form below, with your password and authenticator code.',
        'admin-confirm-missing' => 'Please enter your password and authenticator code first, then choose again. Nothing was changed.',
        'admin-not-confirmed' => 'That password or code is not valid, so nothing was changed. Each code works only once, so you may need to wait for the next one.',
        'admin-unlinked' => 'The login was removed, and every other admin session has ended.',
        'admin-email-saved' => 'The notification address was saved.',
        'admin-email-invalid' => 'That is not a usable email address, so nothing was changed.',
        'passkey-renamed' => 'The passkey was renamed.',
        'passkey-bad-name' => 'Please give the passkey a name of 1 to 64 characters.',
        'token-wrong-account' => 'That NETWORK XXIII account isn’t the one linked to the admin, so no token was created.',
        'token-weak-sign-in' => 'No token was created: confirming one needs a new sign-in with a passkey or an authenticator code, not a password alone.',
        'token-author-gone' => 'That author was deleted in the meantime, so no token was created.',
        'author-saved' => 'The author was saved.',
        'author-deleted' => 'The author was deleted. Tokens made for that author no longer work.',
        'author-in-use' => 'This author has articles, perhaps in the trash, so it can’t be deleted.',
        'token-revoked' => 'The token was revoked. It no longer works.',
        'admin-moved' => 'The login was added. It belonged to a reader account until now; that account lost it, and was deleted if it had no other login.',
        'confirm-delete' => 'Please tick the box to confirm the deletion.',
        'account-deleted' => 'Your account was deleted, and you are signed out. Your comments stay, under “[deleted user]”.',
    ];

    public static function fromRequest(ServerRequestInterface $request): ?string
    {
        $key = $request->getQueryParams()['notice'] ?? null;

        return is_string($key) ? self::text($key) : null;
    }

    /**
     * Where a form that asks for the password and code sends a failed confirmation:
     * back to that form, which shows the notice and puts the cursor in the password.
     *
     * @param 'admin-logins'|'admin-email' $form
     */
    public static function confirmFailed(string $form, string $key): string
    {
        return "/account?notice=$key&form=$form#$form";
    }

    public static function text(string $key): ?string
    {
        return self::TEXTS[$key] ?? null;
    }
}
