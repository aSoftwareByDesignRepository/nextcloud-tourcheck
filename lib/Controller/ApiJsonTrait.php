<?php

declare(strict_types=1);

namespace OCA\TourCheck\Controller;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Exception\ConflictException;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\NotFoundException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Support\UniqueConflict;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\L10N\IFactory;

/**
 * Canonical wire shape (api-security-patterns):
 *   success: {"success":true,"data":...}
 *   failure: {"success":false,"error":CODE,"message":...,"fields":{...}}
 * Uniform 404 for "missing" AND "not yours" — no existence oracles.
 */
trait ApiJsonTrait
{
	protected function ok(mixed $data = null, int $status = Http::STATUS_OK): JSONResponse
	{
		if (is_array($data) && isset($data['message']) && is_string($data['message'])) {
			$data['message'] = $this->wireText($data['message'], $this->apiL10n());
		}
		return new JSONResponse(['success' => true, 'data' => $data], $status, [], JSON_INVALID_UTF8_SUBSTITUTE);
	}

	protected function fail(string $error, string $message, array $fields = [], int $status = Http::STATUS_BAD_REQUEST, array $headers = []): JSONResponse
	{
		$l10n = $this->apiL10n();
		$res = new JSONResponse([
			'success' => false,
			'error' => $error,
			'message' => $this->wireText($message, $l10n),
			'fields' => $fields === [] ? new \stdClass() : $this->wireFields($fields, $l10n),
		], $status, [], JSON_INVALID_UTF8_SUBSTITUTE);
		foreach ($headers as $k => $v) {
			$res->addHeader($k, $v);
		}
		return $res;
	}

	protected function apiL10n(): ?IL10N
	{
		try {
			$l10n = \OCP\Server::get(IFactory::class)->get(Constants::APP_ID);
			return $l10n instanceof IL10N ? $l10n : null;
		} catch (\Throwable) {
			return null;
		}
	}

	private function wireText(string $text, ?IL10N $l10n): string
	{
		if ($text === '' || $l10n === null) {
			return $text;
		}
		try {
			return $l10n->t($text);
		} catch (\Throwable) {
			return $text;
		}
	}

	private function wireFields(array $fields, ?IL10N $l10n): array
	{
		$out = [];
		foreach ($fields as $field => $value) {
			$out[$field] = is_string($value) ? $this->wireText($value, $l10n) : $value;
		}
		return $out;
	}

	protected function notFound(): JSONResponse
	{
		return $this->fail(Constants::ERR_NOT_FOUND, 'Not found.', [], Http::STATUS_NOT_FOUND);
	}

	/**
	 * Raw unique-index violations are race losses, not server faults. Service
	 * layers normally converge or translate them first; this boundary backstop
	 * keeps any missed write path a translated 409 instead of an opaque 500.
	 */
	protected function conflictResponse(\Throwable $e): ?JSONResponse
	{
		if (!UniqueConflict::isUniqueConstraintViolation($e)) {
			return null;
		}
		return $this->fail(Constants::ERR_CONFLICT_STALE, 'The record changed. Reload and retry.', [], Http::STATUS_CONFLICT);
	}

	protected function fromThrowable(\Throwable $e): JSONResponse
	{
		if (($conflict = $this->conflictResponse($e)) !== null) {
			return $conflict;
		}
		if ($e instanceof NotFoundException) {
			return $this->notFound();
		}
		if ($e instanceof \OCP\AppFramework\Db\DoesNotExistException) {
			return $this->notFound();
		}
		if ($e instanceof ValidationException) {
			if ($e->errorCode === Constants::ERR_NOT_FOUND) {
				return $this->notFound();
			}
			return $this->fail($e->errorCode, $e->getMessage(), $e->fields, $e->httpStatus);
		}
		if ($e instanceof ConflictException) {
			return $this->fail($e->getErrorCode(), $e->getMessage(), [], Http::STATUS_CONFLICT);
		}
		/* LockGuard exhausts its retry budget → LockedException. A contended
		   lock is retryable — 409 + Retry-After, never an opaque 500 (the
		   client may resubmit immediately, same request). */
		if ($e instanceof \OCP\Lock\LockedException) {
			return $this->fail(Constants::ERR_BUSY, 'Busy — retry shortly.', [], Http::STATUS_CONFLICT, ['Retry-After' => '1']);
		}
		if ($e instanceof DomainException) {
			// Uniform 404: an ID-scoped access-denied must be indistinguishable
			// from not-found on the wire (existence oracle).
			if ($e->errorCode === Constants::ERR_ACCESS_DENIED) {
				return $this->notFound();
			}
			$headers = [];
			if ($e->retryAfterSeconds !== null) {
				$headers['Retry-After'] = (string)$e->retryAfterSeconds;
			}
			return $this->fail($e->errorCode, $e->getMessage(), [], $e->httpStatus, $headers);
		}
		// Never leak internals; always log for ops.
		try {
			\OCP\Server::get(\Psr\Log\LoggerInterface::class)->error(
				'TourCheck API unexpected error: ' . $e->getMessage(),
				['app' => 'tourcheck', 'exception' => $e],
			);
		} catch (\Throwable) {
		}
		return $this->fail('SERVER_ERROR', 'Unexpected error', [], Http::STATUS_INTERNAL_SERVER_ERROR);
	}

	/** Strict bool parse — the literal string "false" must never be truthy. */
	protected function bodyBool(array $body, string $key, bool $default = false): bool
	{
		$v = $body[$key] ?? null;
		if ($v === null) {
			return $default;
		}
		if (is_bool($v)) {
			return $v;
		}
		return in_array($v, [1, '1', 'true'], true);
	}

	/** Strict int id parse — "2.9", "2e3", " 5" are all rejected. */
	protected function strictId(mixed $raw, string $field): int
	{
		if (is_int($raw)) {
			return $raw;
		}
		if (is_string($raw) && preg_match('/^\d+$/', $raw) === 1) {
			return (int)$raw;
		}
		throw new ValidationException(Constants::ERR_VALIDATION, 'Invalid id.', [$field => 'invalid']);
	}

	/** Optional string body field — arrays must never cast to the literal string "Array". */
	protected function optionalString(array $body, string $field, string $message): ?string
	{
		if (!array_key_exists($field, $body) || $body[$field] === null) {
			return null;
		}
		if (!is_string($body[$field])) {
			throw new ValidationException(Constants::ERR_VALIDATION, $message, [$field => 'invalid']);
		}
		return $body[$field];
	}

	/** CAS precondition from body.revision or If-Match-Revision header. */
	protected function revisionPrecondition(array $body): ?int
	{
		$header = trim((string)$this->request->getHeader('If-Match-Revision'));
		if ($header !== '') {
			return preg_match('/^\d+$/', $header) === 1 ? (int)$header : null;
		}
		if (isset($body['revision'])) {
			// Strict int — "2.9" must not silently become 2 (fail-closed CAS).
			if (is_int($body['revision'])) {
				return $body['revision'];
			}
			if (is_string($body['revision']) && preg_match('/^\d+$/', $body['revision']) === 1) {
				return (int)$body['revision'];
			}
			return null;
		}
		return null;
	}
}
