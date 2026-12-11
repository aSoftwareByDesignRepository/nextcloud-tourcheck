<?php

declare(strict_types=1);

namespace OCA\TourCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * FM-05 durable outbox row for cross-app writes (TourCheck producer).
 *
 * @method string getSrcApp()
 * @method void setSrcApp(string $v)
 * @method string getSrcRef()
 * @method void setSrcRef(string $v)
 * @method string getPayloadJson()
 * @method void setPayloadJson(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method int getAttempts()
 * @method void setAttempts(int $v)
 * @method string|null getLastError()
 * @method void setLastError(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class PushOutbox extends Entity
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_PROCESSING = 'processing';
	public const STATUS_DONE = 'done';
	public const STATUS_FAILED = 'failed';

	protected string $srcApp = '';
	protected string $srcRef = '';
	protected string $payloadJson = '';
	protected string $status = self::STATUS_PENDING;
	protected int $attempts = 0;
	protected ?string $lastError = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct()
	{
		$this->addType('srcApp', 'string');
		$this->addType('srcRef', 'string');
		$this->addType('payloadJson', 'string');
		$this->addType('status', 'string');
		$this->addType('attempts', 'integer');
		$this->addType('lastError', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}
}
