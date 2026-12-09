<?php

namespace Config;

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->get('/', static function () {
    return service('response')->setJSON([
        'ok'      => true,
        'service' => 'aicountly-engage-api',
        'version' => 'v1',
        'docs'    => '/api/v1',
    ]);
});

$routes->get('/health', static function () {
    $jwtSecret = (string) env('ENGAGE_JWT_SECRET', '');
    $jwtOk     = $jwtSecret !== '' && strlen($jwtSecret) >= 32;
    $dbUser    = (string) env('ENGAGE_DB_USER', '');
    $dbName    = (string) env('ENGAGE_DB_NAME', '');
    $dbOk      = $dbUser !== '' && $dbName !== '';
    $consoleOk = (string) env('CONSOLE_API_BASE_URL', '') !== '' && (string) env('CONSOLE_API_TOKEN', '') !== '';
    $roleSyncOk = (string) env('CONSOLE_API_URL', '') !== '' && (string) env('CONSOLE_API_TOKEN', '') !== '';
    $workerOk  = (string) env('WORKER_BASE_URL', '') !== '' && (string) env('WORKER_API_TOKEN', '') !== '';
    $reachOk   = (string) env('REACH_INBOUND_TOKEN', '') !== '';
    $svcKeyOk  = (string) env('ENGAGE_SERVICE_KEY', '') !== '';
    $partnerOk = (string) env('PARTNER_PORTAL_API_URL', '') !== '' && (string) env('PARTNER_PORTAL_ADMIN_KEY', '') !== '';
    $sellerKeyOk = strlen(trim((string) env('SELLER_PORTAL_KEY', ''))) >= 32;
    $dataKeyOk = (new \App\Libraries\Seller\SellerCrypto())->isConfigured();

    $dbAlive = false;
    if ($dbOk) {
        try {
            $db = \Config\Database::connect();
            $db->query('SELECT 1');
            $dbAlive = true;
        } catch (\Throwable $e) {
            $dbAlive = false;
        }
    }

    $ok = $jwtOk && $dbOk && $dbAlive;

    return service('response')->setJSON([
        'ok'        => $ok,
        'service'   => 'aicountly-engage-api',
        'status'    => $ok ? 'ready' : 'misconfigured',
        'timestamp' => gmdate('c'),
        'checks'    => [
            'jwt_secret'          => $jwtOk ? 'ok' : 'missing or too short (need 32+ chars in api/.env)',
            'db_env'              => $dbOk ? 'ok' : 'missing ENGAGE_DB_USER / ENGAGE_DB_NAME',
            'db_connection'       => $dbAlive ? 'ok' : 'unreachable',
            'console_outbound'    => $consoleOk ? 'ok' : 'CONSOLE_API_* not configured',
            'console_role_sync'   => $roleSyncOk ? 'ok' : 'CONSOLE_API_URL / CONSOLE_API_TOKEN not set — token refresh cannot re-check roles with Console (required in production)',
            'worker_outbound'     => $workerOk ? 'ok' : 'WORKER_* not configured',
            'reach_inbound_token' => $reachOk ? 'ok' : 'REACH_INBOUND_TOKEN not set',
            'console_inbound_key' => $svcKeyOk ? 'ok' : 'ENGAGE_SERVICE_KEY not set',
            'partner_portal'      => $partnerOk ? 'ok' : 'PARTNER_PORTAL_API_URL / PARTNER_PORTAL_ADMIN_KEY not configured — Partner Master screen will fail',
            'seller_portal_key'   => $sellerKeyOk ? 'ok' : 'SELLER_PORTAL_KEY missing or shorter than 32 characters — seller.aicountly.com gets 503',
            'seller_data_key'     => $dataKeyOk ? 'ok' : 'ENGAGE_DATA_KEY not set — seller KYC cannot be stored (503)',
            'seller_mailer'       => \Config\Services::sellerMailer()->status(),
            'reach_outcomes'      => \Config\Services::reachOutcomes()->status(),
            'finance_payouts'     => \Config\Services::financePayouts()->status(),
            'manage_inbound'      => \App\Libraries\AicS2s\AicS2sConfig::forClient('manage')->status(),
            'myaicountly_inbound' => \App\Libraries\AicS2s\AicS2sConfig::forClient('myaicountly')->status(),
            'website_inbound'     => \App\Libraries\AicS2s\AicS2sConfig::forClient('website')->status(),
            'manage_outbound'     => \Config\Services::entitlementOutbox()->client()->status(),
            'entitlement_outbox'  => \Config\Services::entitlementOutbox()->status(),
            'finance_inbound_key' => strlen(trim((string) env('ENGAGE_INBOUND_FINANCE_KEY', ''))) >= 32 ? 'ok' : 'ENGAGE_INBOUND_FINANCE_KEY missing or shorter than 32 characters — Finance payout status updates get 503',
        ],
    ]);
});

$routes->group('v1', static function ($routes) {
    // Public auth endpoints — no JWT.
    $routes->post('auth/login', 'Api\\V1\\AuthController::login');
    $routes->get('auth/sso-callback', 'Api\\V1\\AuthController::ssoCallback');
    $routes->post('auth/controller-sso', 'Api\\V1\\AuthController::controllerSso');
    $routes->post('auth/console-session', 'Api\\V1\\AuthController::consoleSession');
    $routes->post('auth/refresh', 'Api\\V1\\AuthController::refresh');

    // Portal endpoints Console calls back into Engage.
    // Auth: Authorization: Bearer <ENGAGE_SERVICE_KEY>
    $routes->group('portal/bot', ['filter' => 'console-portal'], static function ($routes) {
        $routes->get('health',              'Portal\\HealthController::show');
        $routes->get('reports',             'Portal\\ReportsController::index');
        $routes->get('reports/(:num)',      'Portal\\ReportsController::show/$1');
        $routes->put('mode',                'Portal\\ModeController::update');
        $routes->post('approval-callback',  'Portal\\ApprovalCallbackController::store');
    });

    // seller.aicountly.com BFF → Engage (docs/SELLER_PROGRAM.md). Every route: X-Seller-Portal-Key
    // (SELLER_PORTAL_KEY); signed-in routes also X-Seller-Session. Idempotency-Key replays writes.
    $routes->group('seller-portal', ['filter' => 'seller-portal-key'], static function ($routes) {
        // Shapes: seller-aicountly docs/ENGAGE_SELLER_API.md (27 endpoints) + a few Engage extras.
        $P = 'SellerPortal\\';
        $idem    = ['filter' => 'idempotency'];
        $session = ['filter' => 'seller-session'];
        $sessionIdem = ['filter' => ['seller-session', 'idempotency']];

        $routes->get('health',                        $P . 'HealthController::show');
        $routes->post('applications',                 $P . 'ApplicationsController::create', $idem);
        $routes->post('auth/login',                   $P . 'AuthController::login');
        $routes->post('auth/login/otp',               $P . 'AuthController::otp');
        $routes->post('auth/logout',                  $P . 'AuthController::logout');
        $routes->post('auth/activation/inspect',      $P . 'AuthController::activationInspect');
        $routes->post('auth/activation',              $P . 'AuthController::activate');
        $routes->post('auth/password-reset/request',  $P . 'AuthController::resetRequest');
        $routes->post('auth/password-reset/inspect',  $P . 'AuthController::resetInspect');
        $routes->post('auth/password-reset',          $P . 'AuthController::reset');

        $routes->get('me',                            $P . 'AccountController::me', $session);
        $routes->patch('me',                          $P . 'AccountController::updateMe', $sessionIdem);
        $routes->post('me/password',                  $P . 'AccountController::password', $session);
        $routes->get('dashboard',                     $P . 'AccountController::dashboard', $session);
        $routes->get('agreement',                     $P . 'AccountController::agreement', $session);
        $routes->post('agreement/acceptances',        $P . 'AccountController::acceptAgreement', $sessionIdem);
        $routes->get('referral',                      $P . 'AccountController::referral', $session);
        $routes->get('kyc',                           $P . 'KycController::show', $session);
        $routes->put('kyc',                           $P . 'KycController::saveDraft', $sessionIdem);
        $routes->post('kyc/submission',               $P . 'KycController::submit', $sessionIdem);
        $routes->post('kyc/documents',                $P . 'KycController::upload', $sessionIdem);
        $routes->delete('kyc/documents/(:segment)',   $P . 'KycController::deleteDocument/$1', $sessionIdem);
        $routes->get('kyc/documents/(:segment)',      $P . 'KycController::download/$1', $session);
        $routes->post('leads',                        $P . 'LeadsController::create', $sessionIdem);
        $routes->get('leads',                         $P . 'LeadsController::index', $session);
        $routes->get('leads/(:segment)',              $P . 'LeadsController::show/$1', $session);
        $routes->get('commissions',                   $P . 'EarningsController::commissions', $session);
        $routes->get('payouts',                       $P . 'EarningsController::payouts', $session);
        $routes->get('payouts/(:segment)',            $P . 'EarningsController::payout/$1', $session);
        $routes->get('payouts/(:segment)/statement',  $P . 'EarningsController::statement/$1', $session);
        // Licences: buy, keep in stock, apply to a customer (docs/SELLING_LICENCES.md §7).
        $routes->get('licence-catalogue',                       $P . 'LicencesController::catalogue', $session);
        $routes->get('licence-orders',                          $P . 'LicencesController::index', $session);
        $routes->post('licence-orders',                         $P . 'LicencesController::create', $sessionIdem);
        $routes->get('licence-orders/(:segment)',               $P . 'LicencesController::show/$1', $session);
        $routes->post('licence-orders/(:segment)/cancel',       $P . 'LicencesController::cancel/$1', $sessionIdem);
        $routes->post('licence-orders/(:segment)/payment-link', $P . 'LicencesController::paymentLink/$1', $session);
        $routes->get('licence-stock',                           $P . 'LicencesController::stock', $session);
        $routes->post('licence-stock/(:segment)/apply',         $P . 'LicencesController::apply/$1', $sessionIdem);
        $routes->post('customers/lookup',                       $P . 'LicencesController::lookup', $session);
        $routes->get('customer-licences',                       $P . 'LicencesController::customerLicences', $session);
    });

    // finance.aicountly.org → Engage: payout status per item (X-Finance-Key = ENGAGE_INBOUND_FINANCE_KEY).
    $routes->post('inbound/finance/payout-status', 'Inbound\\FinanceController::payoutStatus', ['filter' => 'finance-inbound']);
    // Finance → Engage: a payment it has re-read from the provider and invoiced. For a
    // token order this is the signal that tokens may be granted.
    // Finance signs these with AIC-S2S as client `finance` (its EngagePaymentEventOutbox); X-Finance-Key is still accepted.
    $routes->post('inbound/finance/payment-events', 'Inbound\\FinanceController::paymentEvents', ['filter' => 'finance-events']);

    // AICOUNTLY Email → Engage: signed delivery events (X-Aicountly-Signature over the raw body; no filter).
    // Register with PUT {AICOUNTLY_EMAIL_API_BASE_URL}/service/delivery-webhook; secret → AICOUNTLY_EMAIL_WEBHOOK_SECRET.
    $routes->post('inbound/email/delivery-events', 'Inbound\\EmailDeliveryController::events');

    // manage.aicountly.com (server side) → Engage licensing reads (commerce contract v1 §4, docs/LICENSING.md).
    // AIC-S2S v1 HMAC (filter aic-s2s:manage); 503 inbound_not_configured until ENGAGE_S2S_ENVIRONMENT and a
    // ENGAGE_INBOUND_MANAGE_* key are set. Read keys may only GET; no write route exists in Phase A.
    // Coupons (docs/COUPONS.md §7): Manage keys of scope `quote` only, POST on exactly these two paths. Registered
    // before the group so its POST catch-all does not take them; the group accepts read / issue keys only, so a quote
    // key gets 403 route_not_allowed_for_key anywhere else.
    $routes->post('manage/coupons/preview',  'Inbound\\ManageCouponsController::preview', ['filter' => 'aic-s2s:manage,quote']);
    $routes->post('manage/upgrade-requests', 'Inbound\\ManageCouponsController::upgradeRequest', ['filter' => 'aic-s2s:manage,quote']);
    // Buying AI tokens (docs/TOKEN_CONVERSIONS.md §12). Same quote-scoped key: Manage's
    // SERVER calls these, having already established who is signed in and which company
    // they are in — its browser never reaches Engage. No card number passes through
    // here and nothing here grants tokens; money moves on the gateway's own page and a
    // grant follows only Finance's confirmation.
    $T = 'Inbound\\ManageTokenOrdersController::';
    $routes->post('manage/token-orders/quote',               $T . 'quote',  ['filter' => 'aic-s2s:manage,quote']);
    $routes->post('manage/token-orders',                     $T . 'create', ['filter' => 'aic-s2s:manage,quote']);
    // Reading a customer's own purchases is a read, so it takes the READ key: the quote
    // scope is POST-only (AicS2sConfig::SCOPE_METHODS), and widening that for one listing
    // would widen it for everything the quote key can do.
    $routes->get('manage/token-orders',                      $T . 'index',  ['filter' => 'aic-s2s:manage,read']);
    $routes->post('manage/token-orders/(:segment)/cancel',   $T . 'cancel/$1', ['filter' => 'aic-s2s:manage,quote']);
    $routes->post('manage/token-vouchers/redeem',            $T . 'redeemVoucher', ['filter' => 'aic-s2s:manage,quote']);
    // The holder applies a licence for one company to one of their companies, moves it, or takes it off (docs/LICENSING.md
    // §3.6). Same quote-scoped key: Manage's server calls it after checking the signed-in person is the holder and owns
    // the company. Registered before the group, whose POST catch-all would take it.
    $routes->post('manage/holders/(:segment)/licences/(:segment)/company', 'Inbound\\ManageLicensingController::moveCompany/$1/$2', ['filter' => 'aic-s2s:manage,quote']);
    $routes->group('manage', ['filter' => 'aic-s2s:manage,read,issue'], static function ($routes) {
        $M = 'Inbound\\ManageLicensingController::';
        $routes->get('companies/(:segment)/licences',                    $M . 'licences/$1');
        $routes->get('companies/(:segment)/licences/(:segment)',         $M . 'licence/$1/$2');
        $routes->get('companies/(:segment)/licences/(:segment)/seats',   $M . 'seats/$1/$2');
        $routes->get('companies/(:segment)/activity',                    $M . 'activity/$1');
        // The licences a person holds (D-L2; docs/SELLING_LICENCES.md §8).
        $routes->get('holders/(:segment)/licences',                      $M . 'holderLicences/$1');
        $routes->get('holders/(:segment)/licences/(:segment)',           $M . 'holderLicence/$1/$2');
        $routes->get('holders/(:segment)/licences/(:segment)/seats',     $M . 'holderSeats/$1/$2');
        $routes->get('holders/(:segment)/activity',                      $M . 'holderActivity/$1');
        $routes->get('catalogue',                                        $M . 'catalogue');
        $routes->get('licence-types',                                    $M . 'licenceTypes');
        $routes->match(['POST', 'PUT', 'PATCH', 'DELETE'], '(:any)',     $M . 'noRoute');
    });

    // www.aicountly.com (its PHP server) → Engage: the plans to show against each product (docs/SELLING_LICENCES.md §6).
    // AIC-S2S v1, client website, read key; 503 inbound_not_configured until ENGAGE_INBOUND_WEBSITE_* is set.
    $routes->get('website/catalogue', 'Inbound\\WebsiteCatalogueController::catalogue', ['filter' => 'aic-s2s:website,read']);

    // my.aicountly (server side) → Engage: Basic provisioning after sign-up (contract §3.2, docs/LICENSING.md §5b).
    // AIC-S2S v1, client myaicountly, key scope issue only (503 inbound_not_configured until
    // ENGAGE_INBOUND_MYAICOUNTLY_* is set).
    $routes->post('email/account-links/preview', 'Inbound\\EmailAccountLinksController::preview', ['filter' => 'aic-s2s:email,issue']);
    $routes->post('email/account-links/commit', 'Inbound\\EmailAccountLinksController::commit', ['filter' => 'aic-s2s:email,issue']);
    $routes->post('provisioning/accounts', 'Inbound\\ProvisioningController::accounts', ['filter' => 'aic-s2s:myaicountly,issue']);

    // Internal Reach ingest — validated by X-Portal-Token header.
    $routes->group('internal', ['filter' => 'internal-token'], static function ($routes) {
        $routes->post('reach/leads', 'Internal\\ReachController::ingest');
    });

    // Authenticated portal endpoints (staff JWT). Roles are assigned in
    // Console → Roles & Access and mirrored at sign-in / refresh:
    //   super_admin (Engage Administrator) — everything
    //   member      (Engage Member)        — everything except role:super_admin routes
    $routes->group('', ['filter' => 'jwt'], static function ($routes) {
        $routes->get('me', 'Api\\V1\\AuthController::me');
        $routes->post('auth/logout', 'Api\\V1\\AuthController::logout');
        $routes->get('auth/controller-apps/launcher', 'Api\\V1\\AuthController::controllerAppsLauncher');
        $routes->get('auth/sso/launch-url', 'Api\\V1\\AuthController::ssoLaunchUrl');

        // Settings & audit.
        $routes->get('settings', 'Api\\V1\\SettingsController::index');
        $routes->put('settings', 'Api\\V1\\SettingsController::update', ['filter' => 'role:super_admin']);
        $routes->get('audit-logs', 'Api\\V1\\AuditLogsController::index');

        // Dashboard rollups.
        $routes->get('dashboard/summary', 'Api\\V1\\DashboardController::summary');

        // Integration status pages.
        $routes->get('status/worker',       'Api\\V1\\WorkerStatusController::index');
        $routes->get('status/console-sync', 'Api\\V1\\ConsoleSyncStatusController::index');
        $routes->get('status/health',       'Api\\V1\\HealthController::index');

        // Catalogs.
        // Products and plans are the licensing catalogue (offers reference them): every role reads, only super_admin |
        // sales_manager write (any signed-in role, kyc_reviewer included, could rename or deactivate them before).
        $catalogueWrite = 'role:super_admin,sales_manager';
        $routes->resource('products', ['controller' => 'Api\\V1\\ProductsController', 'only' => ['index', 'show']]);
        $routes->resource('products', ['controller' => 'Api\\V1\\ProductsController', 'only' => ['create', 'update', 'delete'], 'filter' => $catalogueWrite]);
        $routes->resource('plans',    ['controller' => 'Api\\V1\\PlansController', 'only' => ['index', 'show']]);
        $routes->resource('plans',    ['controller' => 'Api\\V1\\PlansController', 'only' => ['create', 'update', 'delete'], 'filter' => $catalogueWrite]);
        $routes->resource('lead-sources',    ['controller' => 'Api\\V1\\LeadSourcesController']);
        $routes->resource('pipeline-stages', ['controller' => 'Api\\V1\\PipelineController']);
        $routes->get('pipeline/summary', 'Api\\V1\\PipelineController::summary');

        // Partner Master — Engage owns every partner write; partner.aicountly.com only reads.
        // Engage Administrator only (it was open to every signed-in role before the seller programme).
        $partnerOnly = ['filter' => 'role:super_admin'];
        $routes->post('partners/(:num)/activate',   'Api\\V1\\PartnersController::activate/$1', $partnerOnly);
        $routes->post('partners/(:num)/deactivate', 'Api\\V1\\PartnersController::deactivate/$1', $partnerOnly);
        $routes->post('partners/(:num)/password',   'Api\\V1\\PartnersController::setPassword/$1', $partnerOnly);
        $routes->post('partners/(:num)/unlock',     'Api\\V1\\PartnersController::unlock/$1', $partnerOnly);
        $routes->post('partners/(:num)/restore',    'Api\\V1\\PartnersController::restore/$1', $partnerOnly);
        $routes->resource('partners', ['controller' => 'Api\\V1\\PartnersController', 'filter' => 'role:super_admin']);

        // Seller programme (docs/SELLER_PROGRAM.md). Roles come from Console (ConsoleRoleSync::CATALOG).
        $sellerView  = ['filter' => 'role:super_admin,sales_manager,seller_manager,kyc_reviewer'];
        $sellerAdmin = ['filter' => 'role:super_admin,seller_manager'];
        $kycReview   = ['filter' => 'role:super_admin,seller_manager,kyc_reviewer'];
        $commission  = ['filter' => 'role:super_admin,sales_manager'];
        $S = 'Api\\V1\\Sellers\\';
        $routes->get('seller-applications',                 $S . 'SellerApplicationsController::index', $sellerView);
        $routes->get('seller-applications/(:num)',          $S . 'SellerApplicationsController::show/$1', $sellerView);
        $routes->post('seller-applications/(:num)/review',  $S . 'SellerApplicationsController::review/$1', $sellerAdmin);
        $routes->post('seller-applications/(:num)/approve', $S . 'SellerApplicationsController::approve/$1', $sellerAdmin);
        $routes->post('seller-applications/(:num)/reject',  $S . 'SellerApplicationsController::reject/$1', $sellerAdmin);

        $routes->get('sellers',                              $S . 'SellersController::index', $sellerView);
        $routes->post('sellers',                             $S . 'SellersController::create', $sellerAdmin);
        $routes->get('sellers/(:num)',                       $S . 'SellersController::show/$1', $sellerView);
        $routes->post('sellers/(:num)/suspend',              $S . 'SellersController::suspend/$1', $sellerAdmin);
        $routes->post('sellers/(:num)/reactivate',           $S . 'SellersController::reactivate/$1', $sellerAdmin);
        $routes->post('sellers/(:num)/terminate',            $S . 'SellersController::terminate/$1', $sellerAdmin);
        $routes->post('sellers/(:num)/resend-activation',    $S . 'SellersController::resendActivation/$1', $sellerAdmin);
        $routes->post('sellers/(:num)/reset-password',       $S . 'SellersController::resetPassword/$1', $sellerAdmin);
        $routes->post('sellers/(:num)/unlock',               $S . 'SellersController::unlock/$1', $sellerAdmin);
        $routes->get('sellers/(:num)/kyc',                   $S . 'SellersController::kyc/$1', $kycReview);
        $routes->get('sellers/(:num)/kyc/documents/(:segment)', $S . 'SellersController::kycDocument/$1/$2', $kycReview);
        $routes->post('sellers/(:num)/kyc/verify',           $S . 'SellersController::kycVerify/$1', $kycReview);
        $routes->post('sellers/(:num)/kyc/reject',           $S . 'SellersController::kycReject/$1', $kycReview);
        $routes->post('sellers/(:num)/kyc/reveal',           $S . 'SellersController::kycReveal/$1', $kycReview);
        $routes->get('seller-kyc',                           $S . 'SellersController::kycQueue', $kycReview);

        $routes->get('seller-agreements',                    $S . 'SellerAgreementsController::index', $sellerView);
        $routes->post('seller-agreements',                   $S . 'SellerAgreementsController::create', $sellerAdmin);
        $routes->put('seller-agreements/(:num)',             $S . 'SellerAgreementsController::update/$1', $sellerAdmin);
        $routes->post('seller-agreements/(:num)/publish',    $S . 'SellerAgreementsController::publish/$1', $sellerAdmin);

        $routes->get('commission-plans',                     $S . 'CommissionPlansController::index', $sellerView);
        $routes->get('commission-plans/(:num)',              $S . 'CommissionPlansController::show/$1', $sellerView);
        $routes->post('commission-plans',                    $S . 'CommissionPlansController::create', $commission);
        $routes->put('commission-plans/(:num)',              $S . 'CommissionPlansController::update/$1', $commission);
        $routes->post('commission-plans/(:num)/publish',     $S . 'CommissionPlansController::publish/$1', $commission);
        $routes->post('commission-plans/(:num)/retire',      $S . 'CommissionPlansController::retire/$1', $commission);
        $routes->post('commission-plans/(:num)/new-version', $S . 'CommissionPlansController::newVersion/$1', $commission);

        $routes->get('commission-entries',                   $S . 'CommissionEntriesController::index', $sellerView);
        $routes->post('commission-entries/(:num)/reverse',   $S . 'CommissionEntriesController::reverse/$1', $commission);
        $routes->get('leads/(:num)/payments',                $S . 'CommissionEntriesController::payments/$1');
        $routes->post('leads/(:num)/payments',               $S . 'CommissionEntriesController::confirmPayment/$1', $commission);
        $routes->post('lead-payments/(:num)/refund',         $S . 'CommissionEntriesController::refund/$1', $commission);
        $routes->get('lead-payments/by-product',             $S . 'CommissionEntriesController::revenueByProduct', $commission);
        $routes->post('leads/(:num)/seller',                 $S . 'CommissionEntriesController::attribute/$1', ['filter' => 'role:super_admin,sales_manager,seller_manager']);
        $routes->get('status/reach-outcomes',                $S . 'CommissionEntriesController::outboxStatus');

        // Licences sellers bought (docs/SELLING_LICENCES.md §7). View: super_admin | sales_manager | seller_manager;
        // confirm an offline payment, cancel, withdraw an unused licence: super_admin | sales_manager.
        $sloView  = ['filter' => 'role:super_admin,sales_manager,seller_manager'];
        $sloAdmin = ['filter' => 'role:super_admin,sales_manager'];
        $routes->get('seller-licence-orders',                            $S . 'SellerLicenceOrdersController::index', $sloView);
        $routes->get('seller-licence-orders/(:segment)',                 $S . 'SellerLicenceOrdersController::show/$1', $sloView);
        $routes->post('seller-licence-orders/(:segment)/confirm-payment', $S . 'SellerLicenceOrdersController::confirmPayment/$1', $sloAdmin);
        $routes->post('seller-licence-orders/(:segment)/cancel',         $S . 'SellerLicenceOrdersController::cancel/$1', $sloAdmin);
        $routes->get('seller-licence-units',                             $S . 'SellerLicenceOrdersController::units', $sloView);
        $routes->post('seller-licence-units/(:segment)/void',            $S . 'SellerLicenceOrdersController::voidUnit/$1', $sloAdmin);

        // Weekly payouts (drafts for finance.aicountly.org). View: super_admin | sales_manager; run / re-send / cancel: super_admin.
        $payoutView  = ['filter' => 'role:super_admin,sales_manager'];
        $payoutAdmin = ['filter' => 'role:super_admin'];
        $routes->get('payout-runs',                          $S . 'PayoutsController::runs', $payoutView);
        $routes->get('payout-runs/preview',                  $S . 'PayoutsController::preview', $payoutView);
        $routes->post('payout-runs',                         $S . 'PayoutsController::createRun', $payoutAdmin);
        $routes->get('payout-runs/(:num)',                   $S . 'PayoutsController::showRun/$1', $payoutView);
        $routes->post('payout-runs/(:num)/resend',           $S . 'PayoutsController::resend/$1', $payoutAdmin);
        $routes->post('payout-runs/(:num)/cancel',           $S . 'PayoutsController::cancel/$1', $payoutAdmin);
        $routes->get('seller-payouts',                       $S . 'PayoutsController::payouts', $payoutView);
        $routes->get('seller-payouts/(:num)',                $S . 'PayoutsController::payout/$1', $payoutView);

        // Licensing, Phase A (docs/LICENSING.md). Read: every signed-in role; write: super_admin | sales_manager.
        $licAdmin = ['filter' => 'role:super_admin,sales_manager'];
        $L = 'Api\\V1\\Licensing\\';
        $routes->get('licence-types',                         $L . 'LicenceTypesController::index');
        $routes->post('licence-types',                        $L . 'LicenceTypesController::create', $licAdmin);
        $routes->put('licence-types/(:num)',                  $L . 'LicenceTypesController::update/$1', $licAdmin);
        $routes->get('entitlement-codes',                     $L . 'EntitlementCodesController::index');
        $routes->get('offers',                                $L . 'OffersController::index');
        $routes->get('offers/basic-readiness',                $L . 'OffersController::basicReadiness');
        $routes->get('offers/price-history/(:segment)',       $L . 'OffersController::priceHistory/$1');
        $routes->get('offers/(:num)',                         $L . 'OffersController::show/$1');
        $routes->post('offers',                               $L . 'OffersController::create', $licAdmin);
        $routes->put('offers/(:num)',                         $L . 'OffersController::update/$1', $licAdmin);
        $routes->delete('offers/(:num)',                      $L . 'OffersController::delete/$1', $licAdmin);
        $routes->post('offers/(:num)/publish',                $L . 'OffersController::publish/$1', $licAdmin);
        $routes->post('offers/(:num)/retire',                 $L . 'OffersController::retire/$1', $licAdmin);
        $routes->post('offers/(:num)/new-version',            $L . 'OffersController::newVersion/$1', $licAdmin);
        $routes->post('offers/(:num)/default',                $L . 'OffersController::setDefault/$1', $licAdmin);
        // Price revisions "with effect from" and sales channels (docs/SELLING_LICENCES.md §4, §5).
        $routes->post('offers/(:num)/revise',                 $L . 'OffersController::revise/$1', $licAdmin);
        $routes->post('offers/(:num)/cancel-schedule',        $L . 'OffersController::cancelSchedule/$1', $licAdmin);
        $routes->post('offers/(:num)/channels',               $L . 'OffersController::channels/$1', $licAdmin);
        $routes->get('holders',                               $L . 'HoldersController::index');
        $routes->get('holders/(:segment)',                    $L . 'HoldersController::show/$1');
        $routes->get('entitlements/outbox',                   $L . 'EntitlementsController::outbox');
        $routes->post('entitlements/outbox/(:num)/requeue',   $L . 'EntitlementsController::requeue/$1', $licAdmin);
        $routes->get('account-companies',                     $L . 'AccountCompaniesController::index');
        $routes->post('account-companies',                    $L . 'AccountCompaniesController::create', $licAdmin);
        $routes->post('account-companies/(:num)/unlink',      $L . 'AccountCompaniesController::unlink/$1', $licAdmin);
        $routes->get('licences',                              $L . 'LicencesController::index');
        $routes->post('licences',                             $L . 'LicencesController::create', $licAdmin);
        $routes->get('licences/(:segment)',                   $L . 'LicencesController::show/$1');
        $routes->post('licences/(:segment)/activate',         $L . 'LicencesController::activate/$1', $licAdmin);
        $routes->post('licences/(:segment)/suspend',          $L . 'LicencesController::suspend/$1', $licAdmin);
        $routes->post('licences/(:segment)/reinstate',        $L . 'LicencesController::reinstate/$1', $licAdmin);
        $routes->post('licences/(:segment)/revoke',           $L . 'LicencesController::revoke/$1', $licAdmin);
        $routes->post('licences/(:segment)/renew',            $L . 'LicencesController::renew/$1', $licAdmin);
        $routes->post('licences/(:segment)/extend',           $L . 'LicencesController::extend/$1', $licAdmin);
        $routes->post('licences/(:segment)/seats',            $L . 'LicencesController::seats/$1', $licAdmin);
        $routes->post('licences/(:segment)/seat-assignments', $L . 'LicencesController::assignSeat/$1', $licAdmin);
        $routes->post('licences/(:segment)/seat-assignments/(:num)/release', $L . 'LicencesController::releaseSeat/$1/$2', $licAdmin);
        $routes->post('licences/(:segment)/invoice-refs',     $L . 'LicencesController::invoiceRef/$1', $licAdmin);
        $routes->post('licences/(:segment)/change-offer',     $L . 'LicencesController::changeOffer/$1', $licAdmin);
        $routes->post('licences/(:segment)/company',          $L . 'LicencesController::company/$1', $licAdmin);

        // Token conversion rates (docs/TOKEN_CONVERSIONS.md). What a model's tokens cost a customer:
        // view super_admin | sales_manager | seller_manager; create / edit / activate / retire and the
        // pricing settings super_admin | sales_manager — the same split as coupons, because this decides
        // what a customer is charged just as directly.
        $tokenView  = ['filter' => 'role:super_admin,sales_manager,seller_manager'];
        $tokenAdmin = ['filter' => 'role:super_admin,sales_manager'];
        $T = 'Api\\V1\\Tokens\\TokenRatesController::';
        $routes->get('token-rates',                   $T . 'index', $tokenView);
        $routes->get('token-rates/catalogue',         $T . 'catalogue', $tokenView);
        $routes->get('token-rates/pricing',           $T . 'pricing', $tokenView);
        $routes->put('token-rates/pricing',           $T . 'setPricing', $tokenAdmin);
        $routes->post('token-rates',                  $T . 'create', $tokenAdmin);
        $routes->put('token-rates/(:num)',            $T . 'update/$1', $tokenAdmin);
        $routes->post('token-rates/(:num)/activate',  $T . 'activate/$1', $tokenAdmin);
        $routes->post('token-rates/(:num)/retire',    $T . 'retire/$1', $tokenAdmin);

        // Gift credits (docs/TOKEN_CONVERSIONS.md §10.5): AI credits given free to a customer's workspace or one
        // company, delivered to AI Pulse by engage:token-grants-push. Same view / admin split as token rates.
        $G = 'Api\\V1\\Tokens\\GiftCreditsController::';
        $routes->get('gift-credits',                  $G . 'index', $tokenView);
        $routes->post('gift-credits',                 $G . 'create', $tokenAdmin);
        $routes->post('gift-credits/(:num)/requeue',  $G . 'requeue/$1', $tokenAdmin);

        // Coupons and quotes (docs/COUPONS.md). View / export: super_admin | sales_manager | seller_manager;
        // create / edit / activate / pause / retire / generate / quote / release / reverse: super_admin | sales_manager.
        $couponView  = ['filter' => 'role:super_admin,sales_manager,seller_manager'];
        $couponAdmin = ['filter' => 'role:super_admin,sales_manager'];
        $C = 'Api\\V1\\Coupons\\CouponsController::';
        $routes->get('coupons',                               $C . 'index', $couponView);
        $routes->post('coupons',                              $C . 'create', $couponAdmin);
        $routes->get('coupons/(:num)',                        $C . 'show/$1', $couponView);
        $routes->put('coupons/(:num)',                        $C . 'update/$1', $couponAdmin);
        $routes->delete('coupons/(:num)',                     $C . 'delete/$1', $couponAdmin);
        $routes->post('coupons/(:num)/activate',              $C . 'activate/$1', $couponAdmin);
        $routes->post('coupons/(:num)/pause',                 $C . 'pause/$1', $couponAdmin);
        $routes->post('coupons/(:num)/retire',                $C . 'retire/$1', $couponAdmin);
        $routes->get('coupons/(:num)/codes',                  $C . 'codes/$1', $couponView);
        $routes->post('coupons/(:num)/codes',                 $C . 'addCodes/$1', $couponAdmin);
        $routes->get('coupons/(:num)/codes.csv',              $C . 'exportCodes/$1', $couponView);
        $routes->post('coupons/(:num)/codes/(:num)/void',     $C . 'voidCode/$1/$2', $couponAdmin);
        $routes->get('coupon-redemptions',                    $C . 'redemptions', $couponView);
        $routes->post('coupon-redemptions/(:num)/release',    $C . 'release/$1', $couponAdmin);
        $routes->post('coupon-redemptions/(:num)/reverse',    $C . 'reverse/$1', $couponAdmin);
        $routes->get('coupon-report',                         $C . 'report', $couponView);
        $routes->get('quotes',                                $C . 'quotes', $couponView);
        $routes->post('quotes',                               $C . 'createQuote', $couponAdmin);
        $routes->get('quotes/(:segment)',                     $C . 'quote/$1', $couponView);

        // Sales core.
        $routes->resource('accounts', ['controller' => 'Api\\V1\\AccountsController']);
        $routes->resource('contacts', ['controller' => 'Api\\V1\\ContactsController']);

        $routes->get('leads/kanban',            'Api\\V1\\LeadsController::kanban');
        $routes->post('leads/(:num)/assign',    'Api\\V1\\LeadsController::assign/$1');
        $routes->post('leads/(:num)/move-stage','Api\\V1\\LeadsController::moveStage/$1');
        $routes->post('leads/(:num)/score',     'Api\\V1\\LeadsController::score/$1');
        $routes->post('leads/(:num)/note',      'Api\\V1\\LeadsController::note/$1');
        $routes->resource('leads', ['controller' => 'Api\\V1\\LeadsController']);
        $routes->get('leads/(:num)/activities', 'Api\\V1\\LeadsController::activities/$1');

        // Licensing / subscription.
        $routes->resource('licensing-interests',   ['controller' => 'Api\\V1\\LicensingInterestsController']);
        $routes->resource('subscription-inquiries',['controller' => 'Api\\V1\\SubscriptionInquiriesController']);

        $routes->get('proposals/(:num)/lines',        'Api\\V1\\ProposalsController::lines/$1');
        $routes->post('proposals/(:num)/lines',       'Api\\V1\\ProposalsController::addLine/$1');
        $routes->delete('proposals/(:num)/lines/(:num)', 'Api\\V1\\ProposalsController::removeLine/$1/$2');
        $routes->resource('proposals', ['controller' => 'Api\\V1\\ProposalsController']);

        // Approving / rejecting a discount or an approval request: super_admin | sales_manager only (it used to be any
        // signed-in role — docs/COUPONS.md §2).
        $decide = ['filter' => 'role:super_admin,sales_manager'];
        $routes->post('discount-requests/(:num)/approve', 'Api\\V1\\DiscountRequestsController::approve/$1', $decide);
        $routes->post('discount-requests/(:num)/reject',  'Api\\V1\\DiscountRequestsController::reject/$1', $decide);
        $routes->resource('discount-requests', ['controller' => 'Api\\V1\\DiscountRequestsController']);

        $routes->resource('follow-ups', ['controller' => 'Api\\V1\\FollowUpsController']);
        $routes->post('communication-drafts/(:num)/approve', 'Api\\V1\\CommunicationDraftsController::approve/$1');
        $routes->post('communication-drafts/(:num)/reject',  'Api\\V1\\CommunicationDraftsController::reject/$1');
        $routes->resource('communication-drafts', ['controller' => 'Api\\V1\\CommunicationDraftsController']);

        $routes->resource('renewals', ['controller' => 'Api\\V1\\RenewalsController']);

        // Credit ledger.
        $routes->resource('credit-ledger', ['controller' => 'Api\\V1\\CreditLedgerController']);

        // Campaigns from Reach.
        $routes->resource('campaigns', ['controller' => 'Api\\V1\\CampaignsController']);

        // Sales Bot subsystem.
        $routes->get('bot/settings',  'Api\\V1\\BotSettingsController::index');
        // Bot mode / auto-action config is administrator-only (Engage `member` cannot change it).
        $routes->put('bot/settings',  'Api\\V1\\BotSettingsController::update', ['filter' => 'role:super_admin']);
        $routes->get('bot/actions',   'Api\\V1\\BotActionsController::index');
        $routes->get('bot/queue',     'Api\\V1\\BotQueueController::index');
        $routes->post('bot/queue',    'Api\\V1\\BotQueueController::create');
        $routes->post('bot/queue/(:num)/retry', 'Api\\V1\\BotQueueController::retry/$1');
        $routes->get('bot/reports',           'Api\\V1\\BotReportsController::index');
        $routes->get('bot/reports/(:num)',    'Api\\V1\\BotReportsController::show/$1');
        $routes->get('bot/reports-local',     'Api\\V1\\BotReportsController::localReports');

        // Approvals.
        $routes->post('approvals/(:num)/approve', 'Api\\V1\\ApprovalsController::approve/$1', $decide);
        $routes->post('approvals/(:num)/reject',  'Api\\V1\\ApprovalsController::reject/$1', $decide);
        $routes->post('approvals/(:num)/execute', 'Api\\V1\\ApprovalsController::execute/$1', $decide);
        $routes->resource('approvals', ['controller' => 'Api\\V1\\ApprovalsController']);
    });
});
