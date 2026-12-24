<?php

namespace App\Services;

use App\Entity\AppKey;
use App\Repository\AppKeyRepository;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Auth\Backend\AbstractBasic;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Common base for the HTTP Basic authentication backends (internal, IMAP, LDAP).
 *
 * It rejects empty usernames and passwords before any backend is contacted.
 * sabre/dav hands us `['user', '']` for an `Authorization: Basic base64("user:")` header,
 * and an empty password means an *unauthenticated bind* for LDAP servers, which Active
 * Directory (and OpenLDAP with `allow bind_anon_cred`) answers with success, i.e. it
 * would log the caller in as any user.
 *
 * It also rejects usernames that would not survive being put in a principal URI. sabre
 * derives the principal from the login name (`principals/<username>`), so a name containing
 * a slash would address a different, possibly existing, node: `alice/calendar-proxy-write`
 * is exactly the URI Davis uses for alice's delegation proxy. Only structural characters are
 * refused here, not the stricter set required when creating an account, so that an unusual
 * but working username keeps authenticating.
 *
 * App keys (`<login>*<app_id>`) are checked here too, so they work with every backend.
 */
abstract class AbstractAuth extends AbstractBasic
{
    /**
     * The username as the backend spells it, when that differs from what the client sent.
     */
    private ?string $canonicalUsername = null;

    private ?AppKeyRepository $appKeys = null;

    private ?LoggerInterface $failedLoginLogger = null;

    private ?RequestStack $requestStack = null;

    public function setFailedLoginLogger(LoggerInterface $logger, RequestStack $requestStack): void
    {
        $this->failedLoginLogger = $logger;
        $this->requestStack = $requestStack;
    }

    public function setAppKeyRepository(?AppKeyRepository $appKeys, bool $enabled = true): void
    {
        // When app keys are turned off, we don't keep the repository, so `*` is a normal character
        $this->appKeys = $enabled ? $appKeys : null;
    }

    /**
     * @param string $username
     * @param string $password
     */
    final protected function validateUserPass($username, $password): bool
    {
        $this->canonicalUsername = null;

        if (!is_string($username) || !is_string($password) || '' === $username || '' === $password) {
            return false;
        }

        // `<login>*<app_id>`: if the part after the last `*` is an existing app id, we only
        // check the app key and never call the backend. A wrong secret simply fails.
        // Otherwise we do nothing here, because a real username can contain `*`.
        if (null !== $this->appKeys && false !== ($star = strrpos($username, '*'))) {
            $key = $this->appKeys->findOneByAppId(substr($username, $star + 1));

            if (null !== $key) {
                $login = substr($username, 0, $star);
                $now = new \DateTimeImmutable();

                if ('' === $login || self::breaksPrincipalUri($login) || !$key->accepts($login, $password, $now)) {
                    return false;
                }

                // The login must be an existing account. Otherwise a `*` key could log in with any
                // name, for example a principal left behind by an older version.
                // `*` does not include admins, because they can read all calendars and address books.
                // A key can act as an admin only if the admin's username is in its scope.
                $account = $this->appKeys->findAccount($login, $this->principalPrefix.$login);
                if (null === $account || ($account->getIsAdmin() && !$key->names($login))) {
                    return false;
                }

                if (!$key->wasUsedWithin(AppKey::LAST_USED_THROTTLE, $now)) {
                    $this->appKeys->touch($key, $now);
                }
                $this->appKeys->recordUse($key, $login, $now);

                $this->setCanonicalUsername($login);

                return true;
            }
        }

        if (self::breaksPrincipalUri($username)) {
            return false;
        }

        return $this->checkCredentials($username, $password);
    }

    /**
     * Validates a non-empty username and password against the backend.
     */
    abstract protected function checkCredentials(string $username, string $password): bool;

    /**
     * Backends call this when the directory spells the username differently from what the
     * client sent — LDAP matches `ALICE` against `uid=alice` quite happily. The principal is
     * then built from that spelling instead, so the login, the account and the principal URI
     * cannot drift apart and produce a second, empty account.
     */
    protected function setCanonicalUsername(string $username): void
    {
        // It ends up in a principal URI like any other username
        if ('' !== $username && !self::breaksPrincipalUri($username)) {
            $this->canonicalUsername = $username;
        }
    }

    /**
     * @return array{0: bool, 1: string}
     */
    public function check(RequestInterface $request, ResponseInterface $response)
    {
        $result = parent::check($request, $response);

        if (false === $result[0]) {
            $this->logFailedLogin($request, $response);
        }

        if (true === $result[0] && null !== $this->canonicalUsername) {
            return [true, $this->principalPrefix.$this->canonicalUsername];
        }

        return $result;
    }

    /**
     * One line per refused username and password, so that a tool like fail2ban can ban the address.
     * A request without credentials is not logged: that is how every client starts.
     *
     * The address comes first and the username last, because the username is whatever the client
     * sent: it must not be able to make the line look like it came from another address.
     */
    private function logFailedLogin(RequestInterface $request, ResponseInterface $response): void
    {
        if (null === $this->failedLoginLogger) {
            return;
        }

        $credentials = (new \Sabre\HTTP\Auth\Basic($this->realm, $request, $response))->getCredentials();
        if (null === $credentials) {
            return;
        }

        // Symfony's request knows about the trusted proxies, sabre's does not
        $ip = $this->requestStack?->getMainRequest()?->getClientIp() ?? $request->getRawServerValue('REMOTE_ADDR') ?? 'unknown';

        try {
            $this->failedLoginLogger->warning(sprintf('Failed DAV login from %s for "%s"', $ip, substr($credentials[0], 0, 100)));
        } catch (\Throwable) {
            // A log that cannot be written must not turn the 401 into a 500
        }
    }

    private static function breaksPrincipalUri(string $username): bool
    {
        // Anything that would change the shape of `principals/<username>`:
        //   [/\\]            a forward or back slash, which would add a path segment
        //   [\x00-\x20\x7f]  any control character, plus space (0x20) and DEL (0x7f)
        return 1 === preg_match('~[/\\\\]|[\\x00-\\x20\\x7f]~', $username);
    }
}
