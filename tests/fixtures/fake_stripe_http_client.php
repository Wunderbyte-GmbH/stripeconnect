<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Fake HTTP transport for the Stripe SDK in tests.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stripeconnect\tests;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Answers Stripe SDK requests from prepared responses and records every request.
 *
 * Responses are keyed by "METHOD /path", e.g. "GET /v2/core/accounts/acct_1".
 * A prepared Throwable is thrown instead of answering.
 */
final class fake_stripe_http_client implements ClientInterface {
    /** @var array<string, array|\Throwable> Prepared responses by "METHOD /path". */
    private array $responses = [];

    /** @var array[] Recorded requests (method, path, params, apimode). */
    public array $requests = [];

    /** @var ClientInterface|null Transport that was active before install(). */
    private ?ClientInterface $original = null;

    /**
     * Makes this client the transport of the Stripe SDK.
     */
    public function install(): void {
        $property = new \ReflectionProperty(ApiRequestor::class, '_httpClient');
        $this->original = $property->getValue();
        ApiRequestor::setHttpClient($this);
    }

    /**
     * Restores the transport that was active before install().
     */
    public function uninstall(): void {
        ApiRequestor::setHttpClient($this->original);
    }

    /**
     * Prepares the answer for a request.
     *
     * @param string $method HTTP method, e.g. GET.
     * @param string $path Request path, e.g. /v2/core/accounts/acct_1.
     * @param array|\Throwable $response Decoded response body, or a Throwable to throw.
     */
    public function respond(string $method, string $path, array|\Throwable $response): void {
        $this->responses[strtoupper($method) . ' ' . $path] = $response;
    }

    /**
     * Answers a request of the Stripe SDK.
     *
     * @param string $method HTTP method
     * @param string $absurl Absolute request URL
     * @param array $headers HTTP headers
     * @param array $params Request parameters
     * @param bool $hasfile Whether the request contains a file
     * @param string $apimode Stripe API mode
     * @param int|null $maxnetworkretries Maximum network retries
     * @return array Response body, HTTP status and headers
     */
    public function request($method, $absurl, $headers, $params, $hasfile, $apimode = 'v1', $maxnetworkretries = null) {
        $path = parse_url($absurl, PHP_URL_PATH);
        $this->requests[] = ['method' => strtoupper($method), 'path' => $path, 'params' => $params, 'apimode' => $apimode];

        $key = strtoupper($method) . ' ' . $path;
        if (!array_key_exists($key, $this->responses)) {
            throw new \RuntimeException("Unexpected Stripe request {$key}");
        }
        $response = $this->responses[$key];
        if ($response instanceof \Throwable) {
            throw $response;
        }
        return [json_encode($response), 200, []];
    }
}
