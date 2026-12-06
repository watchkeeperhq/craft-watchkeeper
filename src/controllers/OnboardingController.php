<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\controllers;

use craft\web\Controller;
use Throwable;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\CachePushStateReader;
use watchkeeperhq\watchkeeper\adapters\CacheSendCooldown;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimePush;
use watchkeeperhq\watchkeeper\adapters\Translations;
use watchkeeperhq\watchkeeper\services\Message;
use watchkeeperhq\watchkeeper\services\StatusOverview;
use watchkeeperhq\watchkeeper\services\SystemClock;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

/**
 * Generate key, Test connection and Send report now: control panel only, admins only, POST with CSRF, JSON in and out.
 */
class OnboardingController extends Controller
{
    public const CONNECTED = 'Connected.';

    public const KEY_NOT_GENERATED = 'The key could not be generated.';

    public const COOLING_DOWN = 'A report can be sent once a minute. Try again shortly.';

    protected array|bool|int $allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;

    // allowAdminChanges does not apply: no action changes project config.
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
            $body = $this->keyBody($this->generateKeyPair());
        } catch (Throwable) {
            // No previous exception, so no frame that held the key reaches Craft's error page or log.
            throw new ServerErrorHttpException(Translations::t(self::KEY_NOT_GENERATED));
        }

        return $this->privateResponse($body);
    }

    public function actionTestConnection(): Response
    {
        return $this->sendReport();
    }

    public function actionSendReport(): Response
    {
        if (! (new CacheSendCooldown())->start((new SystemClock())->now()->getTimestamp())) {
            return $this->privateResponse(['connected' => false, 'message' => Translations::t(self::COOLING_DOWN)]);
        }

        return $this->sendReport();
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
     * @return array{privateKey: string, publicKey: string, fingerprint: string}
     */
    protected function keyBody(KeyPair $keyPair): array
    {
        return [
            'privateKey' => $keyPair->secretKeyBase64Url(),
            'publicKey' => $keyPair->publicKeyBase64Url(),
            'fingerprint' => $keyPair->keyId()->value,
        ];
    }

    private function sendReport(): Response
    {
        $result = RuntimePush::scheduler($this->transport())->run(true);

        if ($result->succeeded()) {
            return $this->privateResponse(['connected' => true, 'message' => Translations::message(new Message(self::CONNECTED))]);
        }

        // The attempt just made is now the latest in the history, so Status gives the same fix the Status tab shows.
        $fix = (new StatusOverview(new RuntimeAgentAdapter(), new CachePushStateReader(), new CraftAgentLog()))->run()['fix'];

        return $this->privateResponse(array_filter([
            'connected' => false,
            'message' => Translations::message($result->message()),
            'fix' => $fix === null ? null : Translations::message($fix),
        ], fn (bool|string|null $value): bool => $value !== null));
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
