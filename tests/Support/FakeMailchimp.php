<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Support;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A Mailchimp account that remembers: its lists, their members, and the addresses deleted for good,
 * which its API never takes back. It answers the same 404 for a missing member and a missing list,
 * as the real one does. Nothing here ever leaves the test.
 */
final class FakeMailchimp
{
    public const string LIST_ID = 'a1b2c3d4e5';

    /** @var array<string, array<string, array<string, mixed>>> list id => subscriber hash => member */
    public array $lists = [self::LIST_ID => []];

    /** @var array<string, list<string>> list id => hashes deleted for good */
    public array $deleted = [];

    /** @var array<string, list<array<string, mixed>>> last part of the path => what it answers */
    public array $collections = [];

    /** Every request is answered with it: an HTTP status, or 0 when nobody answers */
    public ?int $failure = null;

    /** Only the deletions are answered with it */
    public ?int $deletionFailure = null;

    /** The failures come with no JSON body, as at very high volumes */
    public bool $withoutJson = false;

    /** The member goes away just before the deletion arrives */
    public bool $goneOnDeletion = false;

    /** Runs while a sign-up of the site is on its way, before it lands */
    public ?Closure $duringSignup = null;

    /** @var list<string> `METHOD path` */
    public array $requests = [];

    public static function start(): self
    {
        $account = new self;
        Http::preventStrayRequests();
        Http::fake(fn (Request $request): mixed => $account->answer($request));

        return $account;
    }

    /**
     * @param  array<string, mixed>  $member
     */
    public function subscribe(string $email, array $member = [], string $listId = self::LIST_ID): void
    {
        $this->lists[$listId][self::hash($email)] = [
            'id' => self::hash($email),
            'email_address' => trim($email),
            'status' => 'subscribed',
            'merge_fields' => [],
            'tags' => [],
            'tags_count' => 0,
            ...$member,
        ];
    }

    public function has(string $email, string $listId = self::LIST_ID): bool
    {
        return isset($this->lists[$listId][self::hash($email)]);
    }

    public static function hash(string $email): string
    {
        return md5(mb_strtolower(trim($email)));
    }

    private function answer(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $this->requests[] = $request->method().' '.$path;

        if ($this->failure === 0) {
            return Http::failedConnection()($request);
        }

        if ($this->failure !== null) {
            return $this->error($this->failure);
        }

        if (preg_match('#^/3\.0/lists/(\w+)(?:/members/([0-9a-f]{32}))?(?:/(.+))?$#', $path, $parts) !== 1) {
            return Http::response(['lists' => array_map(
                static fn (string $id): array => ['id' => $id, 'name' => 'Socios', 'subscribe_url_long' => 'https://example.us21.list-manage.com/subscribe?u=1&id='.$id],
                array_keys($this->lists),
            )]);
        }

        $listId = $parts[1];
        $hash = $parts[2] ?? '';
        $rest = $parts[3] ?? '';

        if (! isset($this->lists[$listId])) {
            return $this->error(404);
        }

        if ($hash === '') {
            return $rest === '' ? Http::response(['id' => $listId]) : $this->collection($rest, $request);
        }

        if ($request->method() === 'PUT') {
            return $this->put($listId, $hash, $request);
        }

        if (! isset($this->lists[$listId][$hash])) {
            return $this->error(404);
        }

        if ($rest === 'actions/delete-permanent' && $request->method() === 'POST') {
            if ($this->goneOnDeletion) {
                unset($this->lists[$listId][$hash]);

                return $this->error(404);
            }

            if ($this->deletionFailure !== null) {
                return $this->error($this->deletionFailure);
            }

            unset($this->lists[$listId][$hash]);
            $this->deleted[$listId][] = $hash;

            return Http::response('', 204);
        }

        return $rest === '' ? Http::response($this->lists[$listId][$hash]) : $this->collection($rest, $request);
    }

    private function put(string $listId, string $hash, Request $request): PromiseInterface
    {
        if (in_array($hash, $this->deleted[$listId] ?? [], true)) {
            return Http::response(['title' => 'Forgotten Email Not Subscribed', 'detail' => $request['email_address'].' was permanently deleted'], 400);
        }

        if ($this->duringSignup instanceof Closure) {
            ($this->duringSignup)();
        }

        // Fields that are not sent stay as they were
        $fields = [...($this->lists[$listId][$hash]['merge_fields'] ?? []), ...($request->data()['merge_fields'] ?? [])];
        $this->subscribe((string) $request['email_address'], ['status' => 'pending', 'merge_fields' => $fields], $listId);

        return Http::response(['status' => 'pending']);
    }

    private function collection(string $rest, Request $request): PromiseInterface
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $items = array_slice($this->collections[$rest] ?? [], (int) ($query['offset'] ?? 0), (int) ($query['count'] ?? 10));

        $key = match (true) {
            $rest === 'merge-fields' => 'merge_fields',
            $rest === 'interest-categories' => 'categories',
            str_ends_with($rest, '/interests') => 'interests',
            $rest === 'activity-feed' => 'activity',
            default => $rest,
        };

        return Http::response([$key => $items]);
    }

    private function error(int $status): PromiseInterface
    {
        if ($this->withoutJson) {
            return Http::response('<html></html>', $status);
        }

        if ($status >= 300 && $status < 400) {
            return Http::response('', $status, ['Location' => 'https://us21.api.mailchimp.com/3.0/lists/'.self::LIST_ID]);
        }

        return Http::response(['title' => 'Problem', 'status' => $status, 'detail' => 'ana.example@example.com'], $status);
    }
}
