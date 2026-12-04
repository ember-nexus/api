<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General\Guide;

use App\Tests\EndToEndTests\Command\BaseCronTestCase;
use App\Tests\EndToEndTests\Endpoint\User\UserRolesTestTrait;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the curl commands of the guide "Defining a schema" (`docs/src/data/pages/02-guide/11-defining-a-schema.mdx`)
 * against the API, in the order of the guide, and compares the status code of every response with the one which the
 * guide shows below the command (`<Code lang="http" code="HTTP/1.1 201 Created" />`). A command which can not be
 * copied, or a status which is outdated, therefore fails this test.
 *
 * How the guide is turned into requests:
 *
 * - every fenced `bash` block which starts with `curl` is a request; its method (`-X`, otherwise `POST` with `-d` and
 *   `GET`), headers (`-H`), body (`-d`) and URL are parsed, `-v` and other flags without influence are ignored,
 * - `https://api.example.com` is replaced with the API of the test (`API_DOMAIN`),
 * - the token of the guide (the one in the documented response of `POST /token`) is replaced with the token which
 *   `POST /token` really returned, as tokens are random,
 * - the placeholders `<uuid of the migration>` and `<uuid of the place>` are replaced with the id of the element
 *   which the last `POST /migration` and `POST /` created, taken from the `Location` header,
 * - after `PATCH /migration/<uuid>` (which queues the migration) the command `migration:run` is executed, which is the
 *   background job that the guide waits for.
 *
 * The test is part of the group `command`, as `migration:run` also executes the migrations of other tests.
 */
#[Group('command')]
class DefiningASchemaGuideTest extends BaseCronTestCase
{
    use UserRolesTestTrait;

    private const string GUIDE = __DIR__.'/../../../../docs/src/data/pages/02-guide/11-defining-a-schema.mdx';
    private const string DOCUMENTED_API = 'https://api.example.com';
    private const string DOCUMENTED_TOKEN_PATTERN = '/secret-token:[A-Za-z0-9]+/';

    /**
     * @return list<array{line: int, command: string, status: int}>
     */
    private function extractRequests(): array
    {
        $guide = \Safe\file_get_contents(self::GUIDE);
        // bash blocks with their position: the status is searched between the end of the block and the next block
        \Safe\preg_match_all('/^```bash\n(curl.*?)\n```$/ms', $guide, $matches, PREG_OFFSET_CAPTURE);

        $requests = [];
        foreach ($matches[1] as $index => [$command, $offset]) {
            $end = $matches[0][$index][1] + strlen($matches[0][$index][0]);
            $next = $matches[0][$index + 1][1] ?? strlen($guide);
            $between = substr($guide, $end, $next - $end);
            $this->assertSame(1, \Safe\preg_match('/HTTP\/1\.1 (\d{3})/', $between, $status), sprintf('The guide shows no status below the curl command at line %d.', $this->lineOf($guide, $offset)));
            $requests[] = [
                'line' => $this->lineOf($guide, $offset),
                'command' => $command,
                'status' => (int) $status[1],
            ];
        }
        $this->assertGreaterThan(5, count($requests), 'The guide contains (almost) no curl commands, the extraction is probably broken.');

        return $requests;
    }

    private function lineOf(string $text, int $offset): int
    {
        return substr_count($text, "\n", 0, $offset) + 1;
    }

    /**
     * Splits a shell command line into its words: whitespace separates, single and double quotes group (the latter with
     * backslash escapes), a backslash directly before a newline continues the line.
     *
     * @return list<string>
     */
    private function splitShellWords(string $command): array
    {
        $words = [];
        $word = '';
        $inWord = false;
        $length = strlen($command);
        for ($i = 0; $i < $length; ++$i) {
            $char = $command[$i];
            if ('\\' === $char && "\n" === ($command[$i + 1] ?? '')) {
                ++$i;
                continue;
            }
            if ("'" === $char || '"' === $char) {
                $inWord = true;
                for (++$i; $i < $length && $command[$i] !== $char; ++$i) {
                    if ('"' === $char && '\\' === $command[$i] && $i + 1 < $length) {
                        ++$i;
                    }
                    $word .= $command[$i];
                }
                continue;
            }
            if (ctype_space($char)) {
                if ($inWord) {
                    $words[] = $word;
                    $word = '';
                    $inWord = false;
                }
                continue;
            }
            $word .= $char;
            $inWord = true;
        }
        if ($inWord) {
            $words[] = $word;
        }

        return $words;
    }

    /**
     * @return array{method: string, url: string, headers: array<string, string>, body: ?string}
     */
    private function parseCurl(string $command): array
    {
        $words = $this->splitShellWords($command);
        $this->assertSame('curl', array_shift($words));
        $method = null;
        $url = null;
        $body = null;
        $headers = [];
        while (null !== ($word = array_shift($words))) {
            switch ($word) {
                case '-X':
                case '--request':
                    $method = array_shift($words);
                    break;
                case '-H':
                case '--header':
                    [$name, $value] = explode(':', (string) array_shift($words), 2);
                    $headers[trim($name)] = trim($value);
                    break;
                case '-d':
                case '--data':
                    $body = array_shift($words);
                    break;
                default:
                    // `-v`, `-s` and the like do not change the request
                    if (!str_starts_with($word, '-')) {
                        $url = $word;
                    }
            }
        }
        $this->assertNotNull($url, 'curl command without URL: '.$command);

        return [
            'method' => strtoupper($method ?? (null !== $body ? 'POST' : 'GET')),
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function testCurlCommandsOfTheGuideWork(): void
    {
        $client = new Client(['base_uri' => $_ENV['API_DOMAIN'], 'http_errors' => false]);
        $documentedToken = null;
        $token = null;
        /** @var array<string, string> $ids placeholder => id */
        $ids = [];

        // earlier runs of this test or of the example generation tests may have left the schema `Place` behind, the
        // guide expects a type without a schema
        $cleanupToken = $this->createTokenWithCapabilities(self::ADMIN_EMAIL, ['schema.manage']);
        $this->runDeleteRequest('/schema/Place', $cleanupToken);

        foreach ($this->extractRequests() as $request) {
            $curl = $this->parseCurl($request['command']);
            $where = sprintf('curl command at line %d of the guide (%s %s)', $request['line'], $curl['method'], $curl['url']);

            // the token of the guide is replaced with the real one, which the first command (`POST /token`) returned
            $authorization = $curl['headers']['Authorization'] ?? null;
            if (null !== $authorization) {
                $this->assertNotNull($token, 'The guide uses a token before it created one, '.$where);
                $this->assertSame(1, \Safe\preg_match(self::DOCUMENTED_TOKEN_PATTERN, $authorization, $used));
                $this->assertSame($documentedToken, $used[0], 'The guide uses different tokens, '.$where);
                $curl['headers']['Authorization'] = 'Bearer '.$token;
            }

            // placeholders like `<uuid of the place>`
            $uri = str_replace(self::DOCUMENTED_API, '', $curl['url']);
            foreach ($ids as $placeholder => $id) {
                $uri = str_replace($placeholder, $id, $uri);
            }
            $this->assertStringNotContainsString('<', $uri, 'Unresolved placeholder, '.$where);

            $options = ['headers' => $curl['headers']];
            if (null !== $curl['body']) {
                \Safe\json_decode($curl['body'], true); // throws if the body of the guide is not valid JSON
                $options['body'] = $curl['body'];
            }
            $response = $client->request($curl['method'], $uri, $options);
            $responseBody = (string) $response->getBody();

            // PUT /schema/<type> answers 204 instead of 201 if the schema existed already (tests running before
            // this one may have created it); everything else has to match the guide
            $expected = $request['status'];
            if ('PUT' === $curl['method'] && 204 === $response->getStatusCode()) {
                $expected = 204;
            }
            $this->assertSame($expected, $response->getStatusCode(), sprintf('Status differs from the guide, %s: %s', $where, $responseBody));

            if ('POST' === $curl['method'] && '/token' === $uri) {
                // the guide documents this token in its response, all further commands use it
                $this->assertSame(1, \Safe\preg_match(self::DOCUMENTED_TOKEN_PATTERN, \Safe\file_get_contents(self::GUIDE), $documented));
                $documentedToken = $documented[0];
                $token = $this->getBody($response)['token'];
            }
            if ('POST' === $curl['method'] && 201 === $response->getStatusCode()) {
                // remember what was created, the guide refers to it in later commands
                if ('/migration' === $uri) {
                    $ids['<uuid of the migration>'] = $this->getUuidFromLocation($response);
                } elseif ('/' === $uri) {
                    $ids['<uuid of the place>'] = $this->getUuidFromLocation($response);
                }
            }
            if ('PATCH' === $curl['method'] && 1 === \Safe\preg_match('#^/migration/[^/]+$#', $uri)) {
                // the background job which runs every minute in production
                [$exitCode, $output] = $this->runConsoleCommand('migration:run');
                $this->assertSame(0, $exitCode, $output);
            }
            if ('GET' === $curl['method'] && 1 === \Safe\preg_match('#^/migration/[^/]+$#', $uri)) {
                $this->assertSame('succeeded', $this->getBody($response)['data']['status'] ?? null, 'The migration did not succeed: '.$responseBody);
            }
            if ('GET' === $curl['method'] && isset($curl['headers']['Prefer'])) {
                $this->assertSame('POINT (10.1228 54.3233)', $this->getBody($response)['data']['location'] ?? null, 'Prefer: geometry=wkt was not applied.');
            }
        }

        $this->assertArrayHasKey('<uuid of the place>', $ids, 'The guide never created a place.');
    }
}
