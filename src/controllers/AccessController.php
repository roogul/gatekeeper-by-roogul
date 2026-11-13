<?php

namespace roogul\gatekeeper\controllers;

use Craft;
use craft\web\Controller;
use roogul\gatekeeper\Plugin;
use yii\web\Response;

/**
 * Front-end: /access/<token>
 */
class AccessController extends Controller
{
    protected array|bool|int $allowAnonymous = ['redeem'];

    private const FAIL_WINDOW = 600;

    public function actionRedeem(string $token): Response
    {
        $plugin = Plugin::getInstance();
        $response = $this->response;
        $response->getHeaders()->set('Cache-Control', 'private, no-store, max-age=0');
        $response->getHeaders()->set('X-Robots-Tag', 'noindex, nofollow');
        $response->getHeaders()->set('Referrer-Policy', 'no-referrer');

        if ($this->isRateLimited()) {
            return $this->fail(429, 'Too many attempts. Try again in a few minutes.');
        }

        $link = $plugin->links->getLinkByToken($token);

        if (!$link) {
            $this->recordFailure();
            return $this->fail(404, 'This link isn’t valid.');
        }

        if ($link->getIsRevoked() || $link->getIsExpired()) {
            return $this->fail(410, 'This link has expired.');
        }

        if ($link->scope === $link::SCOPE_ENTRY && !$link->getDestinationUrl()) {
            return $this->fail(410, 'The page this link pointed to no longer exists.');
        }

        // Already holding this link? Don't spend another use.
        $alreadyHeld = in_array($link->uid, array_map(fn($l) => $l->uid, $plugin->gate->getCookieLinks()), true);

        if (!$alreadyHeld) {
            if (!$link->getCanRedeem() || !$plugin->links->recordRedemption($link)) {
                return $this->fail(410, 'This link has already been used.');
            }
            $plugin->gate->addLinkToCookie($link);
        }

        return $this->redirect($link->getDestinationUrl());
    }

    private function fail(int $status, string $message): Response
    {
        $settings = Plugin::getInstance()->getSettings();

        $this->response->setStatusCode($status);
        $this->response->format = Response::FORMAT_HTML;
        $this->response->data = Plugin::getInstance()->gate->render($settings->expiredTemplate, '_gatekeeper/expired', [
            'message' => $message,
            'status' => $status,
        ]);

        return $this->response;
    }

    private function cacheKey(): string
    {
        return 'gatekeeper:fail:' . md5((string)$this->request->getUserIP());
    }

    private function isRateLimited(): bool
    {
        $max = Plugin::getInstance()->getSettings()->maxFailedAttempts;

        return $max > 0 && (int)Craft::$app->getCache()->get($this->cacheKey()) >= $max;
    }

    private function recordFailure(): void
    {
        $cache = Craft::$app->getCache();
        $count = (int)$cache->get($this->cacheKey());
        $cache->set($this->cacheKey(), $count + 1, self::FAIL_WINDOW);
    }
}
