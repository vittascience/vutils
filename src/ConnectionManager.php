<?php

namespace Utils;

require_once(__DIR__ . "/../vendor/autoload.php");

use DateTime;
use User\Entity\ConnectionToken;
use User\Entity\Regular;
use User\Entity\User;
use User\Entity\UserLoginAttempt;
use Dotenv\Dotenv;
use Otp\Otp;
use Otp\GoogleAuthenticator;
use ParagonIE\ConstantTime\Encoding;

class ConnectionManager
{
    private static $sharedInstance;
    const CONNECTION_TIMEOUT = 86400;
    private $errorResponse = [];
    protected $envVariables;
    protected $failedLoginMaxTries;
    protected $waitingTimeBeforeNewLogin;

    public static function getSharedInstance()
    {
        if (!isset(self::$sharedInstance)) {
            self::$sharedInstance = new ConnectionManager();
        }
        return self::$sharedInstance;
    }

    private function __construct()
    {
        $dir  = is_file('/run/secrets/app_env') ? '/run/secrets' : __DIR__ . '/../../../../';
        $file = is_file('/run/secrets/app_env') ? 'app_env'      : '.env';
        Dotenv::createImmutable($dir, $file)->safeLoad();
        $this->envVariables = $_ENV;
        $this->failedLoginMaxTries = !empty($_ENV['VS_FAILED_LOGIN_MAX_TRIES'])
            ? intval($_ENV['VS_FAILED_LOGIN_MAX_TRIES'])
            : 5;
        $this->waitingTimeBeforeNewLogin = !empty($_ENV['VS_WAITING_TIME_BEFORE_NEW_LOGIN'])
            ? intval($_ENV['VS_WAITING_TIME_BEFORE_NEW_LOGIN'])
            : 120;
    }

    private function em()
    {
        return EntityManagerProvider::get();
    }

    private function checkToken($userId, $token)
    {
        return $this->em()->getRepository(ConnectionToken::class)->isActive((int) $userId, (string) $token);
    }

    public function getToken($userId)
    {
        return $this->em()->getRepository(ConnectionToken::class)->rowOf((int) $userId);
    }

    /** Valeur du jeton du compte, ou null : elle sert aussi de secret CSRF des formulaires du profil. */
    public function tokenOf($userId): ?string
    {
        return $this->em()->getRepository(ConnectionToken::class)->tokenOf((int) $userId);
    }

    public function checkLogin($identifier, $password, $totp_code = false)
    {
        $this->errorResponse = ["success" => false];

        $regular = $this->em()->getRepository(Regular::class)->findOneByEmail((string) $identifier);
        if (!$regular) {
            $this->errorResponse['error'] = "user_not_found";
            return $this->errorResponse;
        }
        $email = $regular->getEmail();

        $lock = $this->em()->getRepository(UserLoginAttempt::class)->lockState($email);
        if ($lock && $lock['count'] >= $this->failedLoginMaxTries) {
            if (time() < $lock['canNotLoginBefore']) {
                $this->errorResponse['error'] = "wrong_credentials";
                $this->errorResponse['failedLoginAttempts'] = $lock['count'];
                $this->errorResponse['canNotLoginBefore'] = $lock['canNotLoginBefore'];
                return $this->errorResponse;
            }
            $this->clearFailedAttempts($email);
        }

        $user = $regular->getUser();
        if (!$user) {
            $this->errorResponse['error'] = "user_not_found";
            return $this->errorResponse;
        }

        if (password_verify((string) $password, (string) $user->getPassword())) {
            if (!$regular->isActive()) {
                $this->saveFailedLoginAttempt($email);
                $this->errorResponse['error'] = "user_not_active";
                return $this->errorResponse;
            }

            if ((string) $user->getTotpSecret() !== '') {
                if (empty($totp_code)) {
                    $this->errorResponse['error'] = "totp_code_required";
                    return $this->errorResponse;
                }
                $otp = new Otp();
                if (!$otp->checkTotp(Encoding::base32DecodeUpper($user->getTotpSecret()), $totp_code)) {
                    // compté comme un mauvais mot de passe : sinon le code 2FA se devine par force brute une fois le mot de passe connu
                    $this->saveFailedLoginAttempt($email);
                    $this->errorResponse['error'] = "wrong_totp_code";
                    return $this->errorResponse;
                }
            }
            $token = $this->createToken($user->getId());
            if ($token !== false) {
                $this->clearFailedAttempts($email);
                return [$user->getId(), $token];
            }
        }

        $this->saveFailedLoginAttempt($email);
        $this->errorResponse['error'] = "wrong_credentials";
        return $this->errorResponse;
    }

    private function createToken($id)
    {
        try {
            return $this->em()->getRepository(ConnectionToken::class)->renew((int) $id);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function deleteToken($id, $token)
    {
        unset($_SESSION["id"]);
        $this->em()->getRepository(ConnectionToken::class)->expire((int) $id, (string) $token);
        return true;
    }

    public function checkConnected()
    {
        if (isset($_SESSION["id"])) {
            return $this->em()->getRepository(User::class)->findAccount($_SESSION["id"]) ?? false;
        }
        return false;
    }

    /** Trop d'échecs récents pour cette clé (e-mail, pseudo d'élève, action sensible) ; une attente écoulée remet le compteur à zéro. */
    public function isLocked(string $key): bool
    {
        $lock = $this->em()->getRepository(UserLoginAttempt::class)->lockState($key);
        if (!$lock || $lock['count'] < $this->failedLoginMaxTries) {
            return false;
        }
        if (time() < $lock['canNotLoginBefore']) {
            return true;
        }
        $this->clearFailedAttempts($key);
        return false;
    }

    public function saveFailedLoginAttempt($email)
    {
        $now = time();
        $this->em()->getRepository(UserLoginAttempt::class)->record((string) $email, $now, $now + $this->waitingTimeBeforeNewLogin);
    }

    public function clearFailedAttempts(string $key): void
    {
        $this->em()->getRepository(UserLoginAttempt::class)->clear($key);
    }
}
