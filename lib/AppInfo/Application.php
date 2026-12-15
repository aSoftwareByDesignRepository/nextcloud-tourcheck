<?php

declare(strict_types=1);

namespace OCA\TourCheck\AppInfo;

use OCP\Lock\ILockingProvider;
use OCP\Files\IRootFolder;
use OCP\App\IAppManager;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\UpgradeBackupService;
use OCA\TourCheck\Support\NavGate;
use OCA\TourCheck\Repair\BackupBeforeUpdate;
use OCA\TourCheck\Repair\EnsureCronJobs;
use OCA\TourCheck\Repair\EnsureGroups;
use OCA\TourCheck\Repair\EnsureTemplates;
use OCA\TourCheck\Repair\EnsureTourCheckSchema;
use OCA\TourCheck\Repair\UninstallDropTables;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCA\TourCheck\Repair\VerifyDeployedTree;

// Bundled splitbrain/phpQRCode lives under lib/Vendor. Nextcloud only autoloads
// OCA\* classes, so map the vendored prefix here (appended — never shadows
// OCP/OC; same pattern as inventorycheck).
spl_autoload_register(static function (string $class): void {
	$prefix = 'splitbrain\\phpQRCode\\';
	if (str_starts_with($class, $prefix)) {
		$file = __DIR__ . '/../Vendor/splitbrain/phpQRCode/'
			. str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
}, true, false);

class Application extends App implements IBootstrap
{
	public const APP_ID = 'tourcheck';

	public function __construct()
	{
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void
	{
		$context->registerService(EnsureCronJobs::class, function ($c): EnsureCronJobs {
			return new EnsureCronJobs(
				$c->get(\OCP\BackgroundJob\IJobList::class),
			);
		});
		$context->registerService(\OCA\TourCheck\Service\SettingsService::class, function ($c): \OCA\TourCheck\Service\SettingsService {
			return new \OCA\TourCheck\Service\SettingsService(
				$c->get(\OCP\IConfig::class),
				$c->get(\OCP\IDBConnection::class),
			);
		});
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
		// Repair steps — explicit factories. Every FQCN named in info.xml
		// MUST be registered with ALL constructor deps (occ upgrade resolves
		// them via the container; a missing arg stalls the upgrade).
		$context->registerService(EnsureTourCheckSchema::class, function ($c): EnsureTourCheckSchema {
			return new EnsureTourCheckSchema(
				$c->get(\OCP\IDBConnection::class),
				$c->get(\OCP\IConfig::class),
			);
		});
		$context->registerService(EnsureGroups::class, function ($c): EnsureGroups {
			return new EnsureGroups(
				$c->get(\OCP\IGroupManager::class),
			);
		});
		$context->registerService(EnsureTemplates::class, function ($c): EnsureTemplates {
			return new EnsureTemplates(
				$c->get(\OCA\TourCheck\Service\TemplateService::class),
			);
		});
		$context->registerService(UninstallDropTables::class, function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->get(\OCP\IDBConnection::class),
				$c->get(\OCP\IConfig::class),
				$c->get(\OCP\Files\IRootFolder::class),
			);
		});
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->get(\OCP\IDBConnection::class),
				$c->get(\OCP\IConfig::class),
				$c->get(IRootFolder::class),
				$c->get(IAppManager::class),
				$c->get(ILockingProvider::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(\OCA\TourCheck\Service\OutboundMailRateLimitService::class, function ($c): \OCA\TourCheck\Service\OutboundMailRateLimitService {
			return new \OCA\TourCheck\Service\OutboundMailRateLimitService(
				$c->get(\OCP\IDBConnection::class),
				$c->get(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate(
				$c->get(UpgradeBackupService::class),
			);
		});

		// Session-CSRF guard: ambient cookie-session mutations must prove a
		// valid requesttoken even when the client sets `OCS-APIRequest`
		// (core passesCSRFCheck short-circuits on that client-controlled
		// header — dutycheck 2026-09-29 lesson).
		$context->registerService(\OCA\TourCheck\Service\CsrfTokenValidator::class, function ($c): \OCA\TourCheck\Service\CsrfTokenValidator {
			return new \OCA\TourCheck\Service\CsrfTokenValidator(
				$c->query(\OC\Security\CSRF\CsrfTokenManager::class),
			);
		});
		$context->registerService(\OCA\TourCheck\Middleware\SessionCsrfMiddleware::class, function ($c): \OCA\TourCheck\Middleware\SessionCsrfMiddleware {
			return new \OCA\TourCheck\Middleware\SessionCsrfMiddleware(
				$c->query(\OCP\IRequest::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCA\TourCheck\Service\CsrfTokenValidator::class),
				$c->query(\OCP\L10N\IFactory::class),
			);
		});
		$context->registerMiddleware(\OCA\TourCheck\Middleware\SessionCsrfMiddleware::class);

		// Without a registered INotifier every notifySite notification is
		// unpreparable — the server drops it on fetch (silent dead alerts).
		$context->registerNotifierService(\OCA\TourCheck\Notification\Notifier::class);

		// Suite flange F11 — advertise check:drive-segments to the mobility app.
		$context->registerCapability(\OCA\TourCheck\Capabilities::class);

		// F17: round status + link candidates for DutyCheck's shift↔round link.
		$context->registerService(\OCA\TourCheck\Public\RoundLinkReadFacade::class, function ($c): \OCA\TourCheck\Public\RoundLinkReadFacade {
			return new \OCA\TourCheck\Public\RoundLinkReadFacade(
				$c->get(\OCA\TourCheck\Db\RoundMapper::class),
				$c->get(\OCA\TourCheck\Db\SiteMapper::class),
			);
		});

		// ── Config & data transfer (test → production) ──────────────────
		$context->registerService(\OCA\TourCheck\ConfigTransfer\TransferManifest::class, fn () => new \OCA\TourCheck\ConfigTransfer\TransferManifest());
		$context->registerService(\OCA\TourCheck\ConfigTransfer\TransferHooks::class, function ($c): \OCA\TourCheck\ConfigTransfer\TransferHooks {
			return new \OCA\TourCheck\ConfigTransfer\TransferHooks(
				$c->query(AccessControlService::class),
				$c->query(\OCA\TourCheck\Service\SettingsService::class),
				$c->query(UpgradeBackupService::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\TourCheck\ConfigTransfer\TransferPendingStore::class, fn ($c) => new \OCA\TourCheck\ConfigTransfer\TransferPendingStore($c->query(IRootFolder::class), $c->query(\OCP\IConfig::class), self::APP_ID,
			$c->query(\Psr\Log\LoggerInterface::class),
		));
		$context->registerService(\OCA\TourCheck\ConfigTransfer\TransferReceiptStore::class, fn ($c) => new \OCA\TourCheck\ConfigTransfer\TransferReceiptStore($c->query(\OCP\IConfig::class), self::APP_ID));
		$context->registerService(\OCA\TourCheck\ConfigTransfer\TransferService::class, function ($c): \OCA\TourCheck\ConfigTransfer\TransferService {
			return new \OCA\TourCheck\ConfigTransfer\TransferService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(IRootFolder::class),
				$c->query(IAppManager::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCA\TourCheck\ConfigTransfer\TransferManifest::class),
				$c->query(\OCA\TourCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\TourCheck\ConfigTransfer\TransferPendingStore::class),
				$c->query(\OCA\TourCheck\ConfigTransfer\TransferReceiptStore::class),
				self::APP_ID,
				$c->query(\OCP\IAppConfig::class),
			);
		});
		$context->registerService(\OCA\TourCheck\BackgroundJob\TransferApplyJob::class, function ($c): \OCA\TourCheck\BackgroundJob\TransferApplyJob {
			return new \OCA\TourCheck\BackgroundJob\TransferApplyJob(
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCA\TourCheck\ConfigTransfer\TransferService::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\TourCheck\Controller\TransferApiController::class, function ($c): \OCA\TourCheck\Controller\TransferApiController {
			return new \OCA\TourCheck\Controller\TransferApiController(
				self::APP_ID,
				$c->query(\OCP\IRequest::class),
				$c->query(\OCA\TourCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\TourCheck\ConfigTransfer\TransferService::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\OCP\Security\Bruteforce\IThrottler::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCP\L10N\IFactory::class),
			);
		});

		// NH-04: instance Dashboard widget (missed/active rounds + open incidents).
		$context->registerDashboardWidget(\OCA\TourCheck\Dashboard\TourCheckWidget::class);

		// NH-04: Flow entity — round missed/completed/skipped + incident
		// created become configurable workflow triggers.
		$context->registerEventListener(
			\OCP\WorkflowEngine\Events\RegisterEntitiesEvent::class,
			\OCA\TourCheck\Listener\RegisterFlowEntityListener::class,
		);
	}

	public function boot(IBootContext $context): void
	{
		$app = $context->getAppContainer();
		// Menu entry only for users with app access — in restricted mode the
		// door is a uniform 404, so the entry must not disclose existence.
		NavGate::register(
			$app,
			'tourcheck.page.index',
			'app.svg',
			'TourCheck',
			10,
			static fn(string $uid): bool => $app->get(AccessControlService::class)->hasAppAccess($uid),
		);
	}
}
