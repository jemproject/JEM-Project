<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

/** One-use codes bind a desk operation to an existing account, never to account login or payment. */
final class JemDeskVerification
{
    public const LIFETIME = 300;
    public const ATTEMPTS = 5;

    /** @return string A six-digit code generated independently of any public identifier. */
    public static function generate(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Bind the code to its complete server-owned context with a server secret.
     * @param string $code Submitted/generated code. @param object $operation Pending operation.
     * @param string $secret Joomla application secret. @return string Keyed digest, never the plaintext code.
     */
    public static function digest(string $code, object $operation, string $secret): string
    {
        if ($secret === '') {
            throw new RuntimeException('COM_JEM_DESK_UNAVAILABLE');
        }
        return hash_hmac('sha256', implode('|', [$operation->operation_reference,
            (int) ($operation->actor_user_id ?? 0), (int) $operation->event_id, (int) ($operation->user_id ?? 0),
            $operation->email_hash, $code]), $secret);
    }

    /**
     * Consume or reject an attempt. The caller must lock and persist the operation even on rejection.
     * @param object $operation Locked pending state. @param string $code Submitted code.
     * @param string $secret Application secret. @param int $now Current UTC timestamp.
     * @return bool Whether this attempt verified and consumed the code.
     */
    public static function verify(object $operation, string $code, string $secret, int $now): bool
    {
        if (!empty($operation->consumed_at) || !empty($operation->verified_at) || empty($operation->otp_hash)
            || (int) $operation->otp_attempts >= self::ATTEMPTS
            || strtotime((string) $operation->otp_expires . ' UTC') <= $now) {
            return false;
        }
        $operation->otp_attempts = (int) $operation->otp_attempts + 1;
        if (!preg_match('/^[0-9]{6}$/D', $code)
            || !hash_equals($operation->otp_hash, self::digest($code, $operation, $secret))) {
            if ($operation->otp_attempts >= self::ATTEMPTS) {
                $operation->otp_hash = null;
            }
            return false;
        }
        $operation->verified_at = $operation->consumed_at = gmdate('Y-m-d H:i:s', $now);
        $operation->otp_hash = null;
        return true;
    }
}
