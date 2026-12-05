<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\controllers;

use craft\web\Controller;
use Throwable;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\RuntimeOnboardingSources;
use watchkeeperhq\watchkeeper\adapters\RuntimePush;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\services\Keygen;
use watchkeeperhq\watchkeeper\services\PrivateKeyReference;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

/**
 * Generate key and Test connection: control panel only, admins only, POST with CSRF, JSON in and out.
 */
class OnboardingController extends Controller
{
    public const CONNECTED = 'Connected.';

    public const KEY_NOT_GENERATED = 'The key could not be generated.';

    protected array|bool|int $allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;

    // allowAdminChanges does not apply: neither action changes project config.
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requireAdmin(false);
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        return parent::beforeAction($action);
    }

    public function actionGenerateKey(): Response
    {
        try {
            $body = $this->keyBody($this->generateKeyPair(), $this->privateKeyVariable());
        } catch (Throwable) {
            // No previous exception, so no frame that held the key reaches Craft's error page or log.
            throw new ServerErrorHttpException(self::KEY_NOT_GENERATED);
        }

        return $this->privateResponse($body);
    }

    public function actionTestConnection(): Response
    {
        $result = RuntimePush::scheduler($this->transport())->run(true);

        return $this->privateResponse([
            'connected' => $result->succeeded(),
            'message' => $result->succeeded() ? self::CONNECTED : $result->line(),
        ]);
    }

    protected function generateKeyPair(): KeyPair
    {
        return KeyPair::generate();
    }

    protected function transport(): HttpTransport
    {
        return new GuzzleHttpTransport();
    }

    /**
     * @return array{privateKey: string, envLine: string, publicKey: string, fingerprint: string}
     */
    protected function keyBody(KeyPair $keyPair, string $variable): array
    {
        return [
            'privateKey' => $keyPair->secretKeyBase64Url(),
            'envLine' => Keygen::envLine($variable, $keyPair),
            'publicKey' => $keyPair->publicKeyBase64Url(),
            'fingerprint' => $keyPair->keyId()->value,
        ];
    }

    private function privateKeyVariable(): string
    {
        $plugin = $this->module;
        $raw = $plugin instanceof Plugin ? ((new RuntimeOnboardingSources($plugin))->rawSettings()['privateKey'] ?? null) : null;

        return PrivateKeyReference::variableName($raw) ?? Keygen::ENV_VARIABLE;
    }

    /**
     * @param array<string, bool|string> $body
     */
    private function privateResponse(array $body): Response
    {
        $response = $this->asJson($body);
        $response->getHeaders()->set('Cache-Control', 'no-store');
        $response->getHeaders()->set('Pragma', 'no-cache');

        return $response;
    }
}
