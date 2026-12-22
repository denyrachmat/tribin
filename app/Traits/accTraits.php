<?php

namespace App\Traits;

use Illuminate\Http\Request;
use App\Traits\gencodeTraits;

trait accTraits
{
    use gencodeTraits;

    /**
     * Global kill switch for the ACC (accounting) interface.
     *
     * Enabled by default (production behaviour unchanged). To stop test
     * transactions from posting journals to the ACC server, set
     * ACC_ENABLED=false in that environment's .env - e.g. on staging.
     * When false: sendACC/getACC/deleteACC/featureList return a controlled
     * response WITHOUT contacting the ACC server.
     *
     * Values live in config/services.php (services.acc.*) so config:cache works
     * and no runtime method reads env() directly.
     */
    protected function accEnabled()
    {
        return filter_var(config('services.acc.enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * ACC base URL, always with a trailing slash. Empty when unconfigured.
     */
    protected function accUrl()
    {
        return rtrim((string) config('services.acc.url'), '/') . '/';
    }

    /**
     * ACC API key. Null when ACC_KEY is not set - callers must fail closed,
     * there is no committed fallback.
     */
    protected function accKey()
    {
        return config('services.acc.key');
    }

    /**
     * Shared Guzzle client with the interface timeouts applied.
     */
    protected function accClient()
    {
        return new \GuzzleHttp\Client([
            'timeout' => config('services.acc.timeout'),
            'connect_timeout' => config('services.acc.connect_timeout'),
        ]);
    }

    /**
     * Safe failure log for the ACC interface: method, host, HTTP status and
     * duration only. The raw Guzzle message and the full URL are never logged
     * or returned - they can carry the path, the query and the credential.
     */
    protected function accLogFailure($method, $e, $durationMs)
    {
        $status = 'no-response';
        if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()) {
            $status = $e->getResponse()->getStatusCode();
        }

        logger(sprintf(
            'ACC %s %s -> %s (%.0fms)',
            $method,
            parse_url((string) config('services.acc.url'), PHP_URL_HOST) ?: 'unconfigured',
            $status,
            $durationMs
        ));
    }

    private function accDisabledResponse($method, $param)
    {
        return response()->json([
            'status' => true,
            'skipped' => true,
            'error' => "ACC interface DISABLED locally (ACC_ENABLED=false) - {$method} not sent",
            'param' => $param,
            'data' => [],
        ], 200);
    }

    public function sendACC($conn, $date, $reference_number, $journal_code, $description, $amount)
    {
        if (!$this->accEnabled()) {
            return $this->accDisabledResponse('post-journal', [
                'cg_code' => $conn,
                'date' => $date,
                'reference_number' => $reference_number,
                'journal_code' => $journal_code,
                'amount' => $amount,
            ]);
        }
        $startedAt = microtime(true);
        try {
            if ($amount < 1) {
                return response()->json([
                    'status' => true,
                    'error' => 'Acc won\'t accept 0 or negative amount, the transaction not posted !',
                    'param' => [
                        'cg_code' => $conn,
                        'date' => $date,
                        'reference_number' => $reference_number,
                        'journal_code' => $journal_code,
                        'description' => $description,
                        'amount' => $amount,
                    ],
                    'data' => [],
                ], 200);
            }
            $checkRef = $this->getACC($conn, $reference_number, false);

            // If $checkRef is a JsonResponse, get the original data
            if ($checkRef instanceof \Illuminate\Http\JsonResponse) {
                $checkRef = $checkRef->getData(true);
            }

            if (isset($checkRef['data']) && count($checkRef['data']) > 0) {
                // return $checkRef;
                $filterClose = array_filter($checkRef['data'], function ($item) {
                    return $item['is_closed'] == 1;
                });

                // Validate Closing
                if (count($filterClose) > 0) {
                    return response()->json([
                        'status' => false,
                        'error' => 'Interface ACC Err: Reference number already closed',
                        'param' => [
                            'cg_code' => $conn,
                            'date' => $date,
                            'reference_number' => $reference_number,
                            'journal_code' => $journal_code,
                            'description' => $description,
                            'amount' => $amount,
                        ],
                        'data' => $filterClose,
                    ], 400);
                }

                // Validate check if reference number already exists
                $filterUnvoid = array_filter($checkRef['data'], function ($item) {
                    return empty($item['voided_at']);
                });

                if (isset($checkRef['data']) && count($filterUnvoid) > 0) {
                    return response()->json([
                        'status' => false,
                        'error' => 'Interface ACC Err: Reference number already exists',
                        'param' => [
                            'cg_code' => $conn,
                            'date' => $date,
                            'reference_number' => $reference_number,
                            'journal_code' => $journal_code,
                            'description' => $description,
                            'amount' => $amount,
                        ],
                        'data' => $filterUnvoid,
                    ], 400);
                }
            }

            $client = $this->accClient();
            $startedAt = microtime(true);
            $response = $client->request('POST', $this->accUrl() . 'api/post-journal', [
                'body' => json_encode([
                    'cg_code' => $conn,
                    'date' => $date,
                    'reference_number' => $reference_number,
                    'journal_code' => $journal_code,
                    'description' => $description,
                    'amount' => $amount,
                ]),
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-API-KEY' => $this->accKey(),
                ]
            ]);

            return json_decode($response->getBody(), true);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            $this->accLogFailure('post-journal', $e, (microtime(true) - $startedAt) * 1000);
            return response()->json([
                'status' => false,
                'error' => 'Interface ACC Err: Failed to post data to API',
                'code' => $e->getCode(),
                'param' => [
                    'cg_code' => $conn,
                    'date' => $date,
                    'reference_number' => $reference_number,
                    'journal_code' => $journal_code,
                    'description' => $description,
                    'amount' => $amount,
                ]
            ], 500);
        }
    }

    public function getACC($conn, $reference_number, $shouldExists = true)
    {
        if (!$this->accEnabled()) {
            if ($shouldExists) {
                return $this->accDisabledResponse('journal-by-reference (read)', [
                    'cg_code' => $conn,
                    'reference_number' => $reference_number,
                ]);
            }
            // Called internally as a pre-check: report "nothing found" so callers
            // treat the reference as new and do not block the local transaction.
            return [];
        }
        $startedAt = microtime(true);
        try {
            $client = $this->accClient();
            $response = $client->request('GET', $this->accUrl() . 'api/journal-by-reference', [
                'query' => [
                    'cg_code' => $conn,
                    'reference_number' => $reference_number,
                ],
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-API-KEY' => $this->accKey(),
                ]
            ]);

            if ($shouldExists) {
                return json_decode($response->getBody(), true);
            } else {
                return json_decode($response->getBody(), true)['data'];
            }

        } catch (\GuzzleHttp\Exception\RequestException $e) {
            $this->accLogFailure('journal-by-reference', $e, (microtime(true) - $startedAt) * 1000);
            if ($shouldExists === false && $e->getCode() == 422) {
                return response()->json([
                    'status' => true,
                    'error' => 'Interface ACC Err: Reference number not found',
                    'param' => [
                        'cg_code' => $conn,
                        'reference_number' => $reference_number,
                    ],
                    'data' => [],
                ], 200);
            }
            return response()->json([
                'error' => 'Failed to get data from API',
                'code' => $e->getCode(),
                'param' => [
                    'cg_code' => $conn,
                    'reference_number' => $reference_number,
                ],
                'data' => [],
            ], 500);
        }
    }

    public function deleteACC($conn, $reference_number)
    {
        if (!$this->accEnabled()) {
            return $this->accDisabledResponse('voidJournal', [
                'cg_code' => $conn,
                'reference_number' => $reference_number,
            ]);
        }
        $startedAt = microtime(true);
        try {
            $checkRef = $this->getACC($conn, $reference_number);

            if ($checkRef instanceof \Illuminate\Http\JsonResponse) {
                $checkRef = $checkRef->getData(true);
            }

            $filterClose = array_filter($checkRef['data'], function ($item) {
                return $item['is_closed'] == 1;
            });

            // Validate Closing
            if (count($filterClose) > 0) {
                return response()->json([
                    'status' => false,
                    'error' => 'Interface ACC Err: Reference number already closed',
                    'param' => [
                        'cg_code' => $conn,
                        'reference_number' => $reference_number,
                    ],
                    'data' => $filterClose,
                ], 400);
            }

            $filterUnvoid = array_filter($checkRef['data'], function ($item) {
                return empty($item['voided_at']);
            });

            // Validate check if reference number not voided yet
            if (isset($checkRef['data']) && count($filterUnvoid) > 0) {
                // return $filterUnvoid;
                foreach ($filterUnvoid as $key => $value) {
                    $client = $this->accClient();
                    $response = $client->request('DELETE', $this->accUrl() . 'api/voidJournal/' . $value['id'], [
                        'headers' => [
                            'Content-Type' => 'application/json',
                            'X-API-KEY' => $this->accKey(),
                        ]
                    ]);

                    return json_decode($response->getBody(), true);
                }
            } else {
                return response()->json([
                    'status' => true,
                    'error' => 'Interface ACC Err: Reference number already voided or not found',
                    'param' => [
                        'cg_code' => $conn,
                        'reference_number' => $reference_number,
                    ],
                    'data' => $filterUnvoid,
                ], 200);
            }
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            $this->accLogFailure('void-journal', $e, (microtime(true) - $startedAt) * 1000);
            return response()->json([
                'error' => 'Failed to delete data from API',
                'code' => $e->getCode(),
                'param' => [
                    'cg_code' => $conn,
                    'reference_number' => $reference_number,
                ]
            ], 500);
        }
    }

    /**
     * Proxy the ACC feature list for one company group.
     *
     * Returns the accounting service payload unchanged, normalised to the
     * { data: [ { name, code }, ... ] } shape the SPA consumes. The API key is
     * added here and never leaves the server; the raw Guzzle message is never
     * returned or logged.
     */
    public function featureList($conn, $cgCode)
    {
        if (!$this->accEnabled()) {
            return $this->accDisabledResponse('feature-list', [
                'cg_code' => $cgCode,
            ]);
        }

        $startedAt = microtime(true);
        try {
            $response = $this->accClient()->request('GET', $this->accUrl() . 'api/feature-list', [
                'query' => [
                    'cg_code' => $cgCode,
                ],
                'headers' => [
                    'Accept' => 'application/json',
                    'X-API-KEY' => $this->accKey(),
                ],
            ]);

            $body = json_decode($response->getBody(), true);
            $list = isset($body['data']) && is_array($body['data']) ? $body['data'] : [];

            return response()->json(['data' => array_values($list)], 200);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            $this->accLogFailure('feature-list', $e, (microtime(true) - $startedAt) * 1000);

            return response()->json([
                'error' => 'Failed to get feature list from ACC API',
                'code' => $e->getCode(),
                'param' => [
                    'cg_code' => $cgCode,
                ],
                'data' => [],
            ], 502);
        }
    }
}
