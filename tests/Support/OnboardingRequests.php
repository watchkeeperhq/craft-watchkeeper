<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use Craft;
use craft\elements\User;
use craft\helpers\App;
use craft\web\Request;
use craft\web\Response;
use RuntimeException;
use Throwable;
use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\Plugin;

/**
 * Runs the onboarding controller inside the console test process with a control panel web request of its own.
 * Craft's own CSRF check needs a web response for its cookie, so it is proved by the web request tests instead.
 */
class OnboardingRequests
{
    /**
     * @param array{method?: string, json?: bool, cp?: bool, user?: ?User, transport?: HttpTransport, whileHoldingKey?: \Closure(string): void, keyPair?: \Closure(): KeyPair} $options
     */
    public static function run(Plugin $plugin, string $action, array $options = []): Response|Throwable
    {
        $request = self::request($options['method'] ?? 'POST', $options['json'] ?? true, $options['cp'] ?? true);
        $response = new Response();
        $controller = new TestOnboardingController('onboarding', $plugin, ['request' => $request, 'response' => $response]);
        $controller->transportUnderTest = $options['transport'] ?? null;
        $controller->whileHoldingKey = $options['whileHoldingKey'] ?? null;
        $controller->keyPairUnderTest = $options['keyPair'] ?? null;
        $user = self::app()->getUser();
        $previousUser = $user->getIdentity();
        $user->setIdentity(array_key_exists('user', $options) ? $options['user'] : self::admin());
        $aliases = [Craft::getAlias('@web', false), Craft::getAlias('@webroot', false)];

        try {
            $result = $controller->runAction($action);

            return $result instanceof Response ? $result : throw new RuntimeException('The action returned no response.');
        } catch (Throwable $thrown) {
            return $thrown;
        } finally {
            $user->setIdentity($previousUser);
            self::restoreAlias('@web', $aliases[0]);
            self::restoreAlias('@webroot', $aliases[1]);
        }
    }

    public static function admin(): User
    {
        $admin = User::find()->admin()->one();

        return $admin instanceof User ? $admin : throw new RuntimeException('The test site has no admin.');
    }

    public static function nonAdmin(): User
    {
        return new User(['id' => 999999, 'admin' => false, 'username' => 'editor', 'email' => 'editor@example.com']);
    }

    private static function request(string $method, bool $json, bool $cp): Request
    {
        $config = [];

        foreach (App::webRequestConfig() as $name => $value) {
            if (is_string($name) && $name !== 'class') {
                $config[$name] = $value;
            }
        }

        $request = new Request([...$config, 'isConsoleRequest' => false, 'isCpRequest' => $cp, 'enableCsrfValidation' => false]);
        $request->getHeaders()->set('X-Http-Method-Override', $method);

        if ($json) {
            $request->getHeaders()->set('Accept', 'application/json');
        }

        return $request;
    }

    private static function restoreAlias(string $alias, string|false $value): void
    {
        Craft::setAlias($alias, $value === false ? null : $value);
    }

    private static function app(): \craft\console\Application
    {
        $app = Craft::$app;

        return $app instanceof \craft\console\Application ? $app : throw new RuntimeException('Craft is not booted as a console application.');
    }
}
