<?php

namespace onedarnleyroad\fleetreporter\controllers;

use Craft;
use craft\web\Controller;
use onedarnleyroad\fleetreporter\services\Client;
use onedarnleyroad\fleetreporter\services\Collector;
use onedarnleyroad\fleetreporter\services\Reporter;
use onedarnleyroad\fleetreporter\services\State;

/**
 * POST ?action=fleet-reporter/ping: Fleet asks for a report, and gets it in the reply.
 *
 * Fleet signs the request with this installation's key and secret, exactly as reports are signed.
 * It answers whenever the installation holds credentials, so it still works when FLEET_URL is unset
 * or the queue has stopped.
 */
class PingController extends Controller
{
    const MAX_SKEW = 300;

    public function init(): void
    {
        parent::init();
        $this->allowAnonymous = ['index' => self::ALLOW_ANONYMOUS_LIVE | self::ALLOW_ANONYMOUS_OFFLINE];
        $this->enableCsrfValidation = false;
    }

    public function actionIndex()
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $state = new State();
        $keyId = $state->get('keyId');
        $secret = $state->secret();
        $sentKey = (string) $request->getHeaders()->get('X-Fleet-Key');
        $timestamp = (string) $request->getHeaders()->get('X-Fleet-Timestamp');
        $nonce = (string) $request->getHeaders()->get('X-Fleet-Nonce');
        $signature = (string) $request->getHeaders()->get('X-Fleet-Signature');

        if (!$keyId || !$secret || !hash_equals((string) $keyId, $sentKey)) {
            return $this->refuse('unknown_key');
        }
        if ($state->get('fingerprint') !== Collector::fingerprint()) {
            // A copied database answering with another installation's credentials.
            return $this->refuse('fingerprint_mismatch');
        }
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_SKEW) {
            return $this->refuse('timestamp_out_of_range');
        }
        $expected = Client::signature($secret, $timestamp, $nonce, $request->getRawBody());
        if ($nonce === '' || !hash_equals($expected, $signature)) {
            return $this->refuse('bad_signature');
        }
        if (!Craft::$app->getCache()->add('fleet-reporter:nonce:' . $nonce, true, self::MAX_SKEW * 2)) {
            return $this->refuse('nonce_reused');
        }

        return $this->asJson((new Reporter($state))->preview('ping'));
    }

    private function refuse(string $error)
    {
        Craft::$app->getResponse()->setStatusCode(401);

        return $this->asJson(['error' => $error]);
    }
}
