<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Admin\Audits;
use App\Http\Controllers\Admin\Settings;
use App\Http\Controllers\Admin\Users;
use Illuminate\Support\Facades\Route;

/**
 * Admin interface routes.
 *
 * Prefix: /admin
 */
Route::group(['prefix' => 'admin', 'middleware' => ['auth', '2fa', 'admin', \App\Http\Middleware\RedirectDuringUpdate::class]], function () {
    Route::get('/', [Admin\DashboardController::class, 'index'])->name('admin.dashboard');
    Route::get('/health', [Admin\HealthController::class, 'index'])->name('admin.health');
    Route::post('/reorder', [Admin\ReorderController::class, 'update'])->name('admin.reorder');
    Route::get('/browse', [Admin\BrowseController::class, 'search'])->name('admin.browse');

    /**
     * Admin system update interface routes.
     *
     * Prefix: /admin/update
     */
    Route::group(['prefix' => 'update'], function () {
        Route::get('/', [Admin\UpdateController::class, 'index'])->name('admin.update');
        Route::post('/check', [Admin\UpdateController::class, 'check'])->name('admin.update.check');
        Route::post('/execute', [Admin\UpdateController::class, 'execute'])->name('admin.update.execute');
        Route::get('/progress', [Admin\UpdateController::class, 'progress'])->name('admin.update.progress');
        Route::get('/status', [Admin\UpdateController::class, 'status'])->name('admin.update.status');
        Route::post('/dismiss', [Admin\UpdateController::class, 'dismiss'])->name('admin.update.dismiss');
    });
    
    /**
     * Admin users interface routes.
     *
     * Prefix: /admin/users
     */
    Route::group(['prefix' => 'users'], function () {
        Route::get('/', [Admin\UsersController::class, 'index'])->name('admin.users');
        Route::get('/create', [Admin\UsersController::class, 'create'])->name('admin.users.create');
        Route::post('/create', [Admin\UsersController::class, 'store'])->name('admin.users.store');
        Route::post('/{user}/verify', [Admin\UsersController::class, 'verify'])->name('admin.users.verify');

        Route::get('/{user}/summary', [Users\SummaryController::class, 'index'])->name('admin.users.summary');
        Route::post('/{user}/impersonate', [Users\SummaryController::class, 'impersonate'])->name('admin.users.impersonate');

        Route::get('/{user}/profile', [Users\ProfileController::class, 'index'])->name('admin.users.profile');
        Route::put('/{user}/profile', [Users\ProfileController::class, 'update'])->name('admin.users.profile.update');
        Route::delete('/{user}', [Admin\UsersController::class, 'destroy'])->name('admin.users.destroy');

        Route::get('/{user}/services', [Users\ServicesController::class, 'index'])->name('admin.users.services');
        Route::get('/{user}/invoices', [Users\InvoicesController::class, 'index'])->name('admin.users.invoices');
        Route::get('/{user}/tickets', [Users\TicketsController::class, 'index'])->name('admin.users.tickets');

        Route::get('/{user}/credits', [Users\CreditsController::class, 'index'])->name('admin.users.credits');
        Route::put('/{user}/credits/{currency}', [Users\CreditsController::class, 'update'])->name('admin.users.credits.update');

        Route::get('/{user}/activity', [Admin\Audits\UserController::class, 'index'])->name('admin.users.activity');
        Route::get('/{user}/activity/{activity}', [Admin\Audits\UserController::class, 'show'])->name('admin.users.activity.show');
        Route::post('/{user}/activity/export', [Admin\Audits\UserController::class, 'export'])->name('admin.users.activity.export');
        Route::post('/{user}/activity/clear', [Admin\Audits\UserController::class, 'clear'])->name('admin.users.activity.clear');
    });

    /**
     * Admin orders interface routes.
     *
     * Prefix: /admin/orders
     */
    Route::group(['prefix' => 'orders'], function () {
        Route::get('/', [Admin\OrdersController::class, 'index'])->name('admin.orders');
        Route::get('/create', [Admin\OrdersController::class, 'create'])->name('admin.orders.create');
        Route::post('/create', [Admin\OrdersController::class, 'store'])->name('admin.orders.store');
        Route::get('/{order}/edit', [Admin\OrdersController::class, 'edit'])->name('admin.orders.edit');
        Route::patch('/{order}/edit', [Admin\OrdersController::class, 'update'])->name('admin.orders.update');
        Route::delete('/{order}', [Admin\OrdersController::class, 'destroy'])->name('admin.orders.destroy');
    });

    /**
     * Admin services interface routes.
     *
     * Prefix: /admin/services
     */
    Route::group(['prefix' => 'services'], function () {
        Route::get('/', [Admin\ServicesController::class, 'index'])->name('admin.services');
        Route::get('/{service}/edit', [Admin\ServicesController::class, 'edit'])->name('admin.services.edit');
        Route::put('/{service}/edit', [Admin\ServicesController::class, 'update'])->name('admin.services.update');
        Route::delete('/{service}', [Admin\ServicesController::class, 'destroy'])->name('admin.services.destroy');

        Route::get('/cancellation', [Admin\Services\CancellationController::class, 'index'])->name('admin.services.cancellations');
        Route::get('/cancellation/{cancellation}/edit', [Admin\Services\CancellationController::class, 'edit'])->name('admin.services.cancellations.edit');
        Route::post('/cancellation/{cancellation}/approve', [Admin\Services\CancellationController::class, 'approve'])->name('admin.services.cancellations.approve');
        Route::post('/cancellation/{cancellation}/reject', [Admin\Services\CancellationController::class, 'reject'])->name('admin.services.cancellations.reject');
        Route::delete('/cancellation/{cancellation}', [Admin\Services\CancellationController::class, 'destroy'])->name('admin.services.cancellations.destroy');

        Route::post('/{service}/create', [Admin\Services\ProvisioningController::class, 'create'])->name('admin.services.create');
        Route::post('/{service}/suspend', [Admin\Services\ProvisioningController::class, 'suspend'])->name('admin.services.suspend');
        Route::post('/{service}/unsuspend', [Admin\Services\ProvisioningController::class, 'unsuspend'])->name('admin.services.unsuspend');
        Route::post('/{service}/terminate', [Admin\Services\ProvisioningController::class, 'terminate'])->name('admin.services.terminate');
        Route::post('/{service}/renew', [Admin\Services\ProvisioningController::class, 'renew'])->name('admin.services.renew');
        Route::post('/{service}/scale', [Admin\Services\ProvisioningController::class, 'scale'])->name('admin.services.scale');
    });

    /**
     * Admin invoices interface routes.
     *
     * Prefix: /admin/invoices
     */
    Route::group(['prefix' => 'invoices'], function () {
        Route::get('/', [Admin\InvoicesController::class, 'index'])->name('admin.invoices');
        Route::get('/create', [Admin\InvoicesController::class, 'create'])->name('admin.invoices.create');
        Route::post('/create', [Admin\InvoicesController::class, 'store'])->name('admin.invoices.store');
        Route::get('/{invoice}/edit', [Admin\InvoicesController::class, 'edit'])->name('admin.invoices.edit');
        Route::put('/{invoice}/edit', [Admin\InvoicesController::class, 'update'])->name('admin.invoices.update');
        Route::delete('/{invoice}', [Admin\InvoicesController::class, 'destroy'])->name('admin.invoices.destroy');
        Route::get('/{invoice}/download', [Admin\InvoicesController::class, 'download'])->name('admin.invoices.download');

        Route::get('/{invoice}/transaction', [Admin\Invoices\TransactionController::class, 'index'])->name('admin.invoices.transaction');
        Route::get('/{invoice}/transaction/create', [Admin\Invoices\TransactionController::class, 'create'])->name('admin.invoices.transaction.create');
        Route::post('/{invoice}/transaction/create', [Admin\Invoices\TransactionController::class, 'store'])->name('admin.invoices.transaction.store');
        Route::delete('/{invoice}/transaction/{transaction}', [Admin\Invoices\TransactionController::class, 'destroy'])->name('admin.invoices.transaction.destroy');

        Route::get('/{invoice}/refund', [Admin\Invoices\RefundController::class, 'index'])->name('admin.invoices.refund');
        Route::post('/{invoice}/refund', [Admin\Invoices\RefundController::class, 'store'])->name('admin.invoices.refund.store');
    });

    /**
     * Admin transactions interface routes.
     *
     * Prefix: /admin/transactions
     */
    Route::group(['prefix' => 'transactions'], function () {
        Route::get('/', [Admin\TransactionsController::class, 'index'])->name('admin.transactions');
        Route::get('/create', [Admin\TransactionsController::class, 'create'])->name('admin.transactions.create');
        Route::post('/create', [Admin\TransactionsController::class, 'store'])->name('admin.transactions.store');
        Route::delete('/{transaction}', [Admin\TransactionsController::class, 'destroy'])->name('admin.transactions.destroy');
    });

    /**
     * Admin broadcasts interface routes.
     *
     * Prefix: /admin/broadcasts
     */
    Route::group(['prefix' => 'broadcasts'], function () {
        Route::get('/', [Admin\BroadcastsController::class, 'index'])->name('admin.broadcasts');
        Route::get('/create', [Admin\BroadcastsController::class, 'create'])->name('admin.broadcasts.create');
        Route::post('/create', [Admin\BroadcastsController::class, 'store'])->name('admin.broadcasts.store');
        Route::get('/{broadcast}/edit', [Admin\BroadcastsController::class, 'edit'])->name('admin.broadcasts.edit');
        Route::put('/{broadcast}/edit', [Admin\BroadcastsController::class, 'update'])->name('admin.broadcasts.update');
        Route::delete('/{broadcast}', [Admin\BroadcastsController::class, 'destroy'])->name('admin.broadcasts.destroy');
    });

    /**
     * Admin tickets interface routes.
     *
     * Prefix: /admin/tickets
     */
    Route::group(['prefix' => 'tickets'], function () {
        Route::get('/', [Admin\TicketsController::class, 'index'])->name('admin.tickets');
        Route::get('/create', [Admin\TicketsController::class, 'create'])->name('admin.tickets.create');
        Route::post('/create', [Admin\TicketsController::class, 'store'])->name('admin.tickets.store');
        Route::get('/{ticket}/edit', [Admin\TicketsController::class, 'edit'])->name('admin.tickets.edit');
        Route::put('/{ticket}/edit', [Admin\TicketsController::class, 'update'])->name('admin.tickets.update');
        Route::patch('/{ticket}', [Admin\TicketsController::class, 'close'])->name('admin.tickets.close');
        Route::delete('/{ticket}', [Admin\TicketsController::class, 'destroy'])->name('admin.tickets.destroy');

        Route::get('/{ticket}/reply', [Admin\Tickets\ReplyController::class, 'index'])->name('admin.tickets.reply');
        Route::post('/{ticket}/reply', [Admin\Tickets\ReplyController::class, 'send'])->name('admin.tickets.reply.send');
        Route::delete('/{ticket}/reply/{message}', [Admin\Tickets\ReplyController::class, 'destroy'])->name('admin.tickets.reply.destroy');
    });

    /**
     * Admin catalogs interface routes.
     *
     * Prefix: /admin/catalogs
     */
    Route::group(['prefix' => 'catalogs'], function () {
        Route::get('/', [Admin\CatalogsController::class, 'index'])->name('admin.catalogs');
        Route::get('/create', [Admin\CatalogsController::class, 'create'])->name('admin.catalogs.create');
        Route::post('/create', [Admin\CatalogsController::class, 'store'])->name('admin.catalogs.store');
        Route::get('/{catalog}/edit', [Admin\CatalogsController::class, 'edit'])->name('admin.catalogs.edit');
        Route::put('/{catalog}/edit', [Admin\CatalogsController::class, 'update'])->name('admin.catalogs.update');
        Route::delete('/{catalog}', [Admin\CatalogsController::class, 'destroy'])->name('admin.catalogs.destroy');
    });

    /**
     * Admin packages interface routes.
     *
     * Prefix: /admin/packages
     */
    Route::group(['prefix' => 'packages'], function () {
        Route::get('/', [Admin\PackagesController::class, 'index'])->name('admin.packages');
        Route::get('/create', [Admin\PackagesController::class, 'create'])->name('admin.packages.create');
        Route::post('/create', [Admin\PackagesController::class, 'store'])->name('admin.packages.store');
        Route::get('/{package}/edit', [Admin\PackagesController::class, 'edit'])->name('admin.packages.edit');
        Route::put('/{package}/edit', [Admin\PackagesController::class, 'update'])->name('admin.packages.update');
        
        Route::get('/{package}/pricing', [Admin\Packages\PricingController::class, 'index'])->name('admin.packages.pricing');
        Route::get('/{package}/pricing/create', [Admin\Packages\PricingController::class, 'create'])->name('admin.packages.pricing.create');
        Route::post('/{package}/pricing/create', [Admin\Packages\PricingController::class, 'store'])->name('admin.packages.pricing.store');
        Route::get('/{package}/pricing/{pricing}/edit', [Admin\Packages\PricingController::class, 'edit'])->name('admin.packages.pricing.edit');
        Route::put('/{package}/pricing/{pricing}/edit', [Admin\Packages\PricingController::class, 'update'])->name('admin.packages.pricing.update');
        Route::delete('/{package}/pricing/{pricing}', [Admin\Packages\PricingController::class, 'destroy'])->name('admin.packages.pricing.destroy');

        Route::get('/{package}/provisioning', [Admin\Packages\ProvisioningController::class, 'index'])->name('admin.packages.provisioning');
        Route::put('/{package}/provisioning', [Admin\Packages\ProvisioningController::class, 'update'])->name('admin.packages.provisioning.update');

        Route::get('/{package}/scaling', [Admin\Packages\ScalingController::class, 'index'])->name('admin.packages.scaling');
        Route::put('/{package}/scaling', [Admin\Packages\ScalingController::class, 'update'])->name('admin.packages.scaling.update');

        Route::get('/{package}/fields', [Admin\Packages\FieldsController::class, 'index'])->name('admin.packages.fields');
        Route::get('/{package}/fields/create', [Admin\Packages\FieldsController::class, 'create'])->name('admin.packages.fields.create');
        Route::post('/{package}/fields/create', [Admin\Packages\FieldsController::class, 'store'])->name('admin.packages.fields.store');
        Route::get('/{package}/fields/{field}/edit', [Admin\Packages\FieldsController::class, 'edit'])->name('admin.packages.fields.edit');
        Route::put('/{package}/fields/{field}/edit', [Admin\Packages\FieldsController::class, 'update'])->name('admin.packages.fields.update');
        Route::delete('/{package}/fields/{field}', [Admin\Packages\FieldsController::class, 'destroy'])->name('admin.packages.fields.destroy');
        Route::delete('/{package}', [Admin\PackagesController::class, 'destroy'])->name('admin.packages.destroy');
    });

    /**
     * Admin variants interface routes.
     *
     * Prefix: /admin/variants
     */
    Route::group(['prefix' => 'variants'], function () {
        Route::get('/', [Admin\VariantsController::class, 'index'])->name('admin.variants');
        Route::get('/create', [Admin\VariantsController::class, 'create'])->name('admin.variants.create');
        Route::post('/create', [Admin\VariantsController::class, 'store'])->name('admin.variants.store');
        Route::get('/{variant}/edit', [Admin\VariantsController::class, 'edit'])->name('admin.variants.edit');
        Route::put('/{variant}/edit', [Admin\VariantsController::class, 'update'])->name('admin.variants.update');
        Route::delete('/{variant}', [Admin\VariantsController::class, 'destroy'])->name('admin.variants.destroy');
        Route::get('/{variant}/options', [Admin\Variants\OptionController::class, 'index'])->name('admin.variants.options');
        Route::get('/{variant}/options/create', [Admin\Variants\OptionController::class, 'create'])->name('admin.variants.options.create');
        Route::post('/{variant}/options/create', [Admin\Variants\OptionController::class, 'store'])->name('admin.variants.options.store');
        Route::get('/{variant}/options/{option}/edit', [Admin\Variants\OptionController::class, 'edit'])->name('admin.variants.options.edit');
        Route::put('/{variant}/options/{option}/edit', [Admin\Variants\OptionController::class, 'update'])->name('admin.variants.options.update');
        Route::delete('/{variant}/options/{option}', [Admin\Variants\OptionController::class, 'destroy'])->name('admin.variants.options.destroy');
    });

    /**
     * Admin coupons interface routes.
     *
     * Prefix: /admin/coupons
     */
    Route::group(['prefix' => 'coupons'], function () {
        Route::get('/', [Admin\CouponsController::class, 'index'])->name('admin.coupons');
        Route::get('/create', [Admin\CouponsController::class, 'create'])->name('admin.coupons.create');
        Route::post('/create', [Admin\CouponsController::class, 'store'])->name('admin.coupons.store');
        Route::get('/{coupon}/edit', [Admin\CouponsController::class, 'edit'])->name('admin.coupons.edit');
        Route::put('/{coupon}/edit', [Admin\CouponsController::class, 'update'])->name('admin.coupons.update');
        Route::delete('/{coupon}', [Admin\CouponsController::class, 'destroy'])->name('admin.coupons.destroy');
    });

    /**
     * Admin provisionings interface routes.
     *
     * Prefix: /admin/provisionings
     */
    Route::group(['prefix' => 'provisionings'], function () {
        Route::get('/', [Admin\ProvisioningsController::class, 'index'])->name('admin.provisionings');
        Route::get('/create', [Admin\ProvisioningsController::class, 'create'])->name('admin.provisionings.create');
        Route::post('/create', [Admin\ProvisioningsController::class, 'store'])->name('admin.provisionings.store');
        Route::get('/{provisioning}/edit', [Admin\ProvisioningsController::class, 'edit'])->name('admin.provisionings.edit');
        Route::put('/{provisioning}/edit', [Admin\ProvisioningsController::class, 'update'])->name('admin.provisionings.update');
        Route::post('/{provisioning}/test', [Admin\ProvisioningsController::class, 'testConnection'])->name('admin.provisionings.test');
        Route::delete('/{provisioning}', [Admin\ProvisioningsController::class, 'destroy'])->name('admin.provisionings.destroy');
    });

    /**
     * Admin TLDs interface routes.
     *
     * Prefix: /admin/tlds
     */
    Route::group(['prefix' => 'tlds'], function () {
        Route::get('/', [Admin\TldsController::class, 'index'])->name('admin.tlds');
        Route::get('/sync-pricing', [Admin\Tlds\PricingSyncController::class, 'index'])->name('admin.tlds.sync');
        Route::post('/sync-pricing', [Admin\Tlds\PricingSyncController::class, 'store'])->name('admin.tlds.sync.store');
        Route::get('/create', [Admin\TldsController::class, 'create'])->name('admin.tlds.create');
        Route::post('/create', [Admin\TldsController::class, 'store'])->name('admin.tlds.store');
        Route::get('/{tld}/edit', [Admin\TldsController::class, 'edit'])->name('admin.tlds.edit');
        Route::put('/{tld}/edit', [Admin\TldsController::class, 'update'])->name('admin.tlds.update');
        Route::delete('/{tld}', [Admin\TldsController::class, 'destroy'])->name('admin.tlds.destroy');
    });

    /**
     * Admin registrants (domain orders) interface routes.
     *
     * Prefix: /admin/registrants
     */
    Route::group(['prefix' => 'registrants'], function () {
        Route::get('/', [Admin\RegistrantsController::class, 'index'])->name('admin.registrants');
        Route::get('/{registrant}/edit', [Admin\RegistrantsController::class, 'edit'])->name('admin.registrants.edit');
        Route::put('/{registrant}/edit', [Admin\RegistrantsController::class, 'update'])->name('admin.registrants.update');
        Route::delete('/{registrant}', [Admin\RegistrantsController::class, 'destroy'])->name('admin.registrants.destroy');

        Route::post('/{registrant}/registrar/create', [Admin\Registrants\RegistrarController::class, 'create'])->name('admin.registrants.registrar.create');
        Route::post('/{registrant}/registrar/transfer', [Admin\Registrants\RegistrarController::class, 'transfer'])->name('admin.registrants.registrar.transfer');
        Route::post('/{registrant}/registrar/renew', [Admin\Registrants\RegistrarController::class, 'renew'])->name('admin.registrants.registrar.renew');
        Route::post('/{registrant}/registrar/suspend', [Admin\Registrants\RegistrarController::class, 'suspend'])->name('admin.registrants.registrar.suspend');
        Route::post('/{registrant}/registrar/unsuspend', [Admin\Registrants\RegistrarController::class, 'unsuspend'])->name('admin.registrants.registrar.unsuspend');
        Route::post('/{registrant}/registrar/sync', [Admin\Registrants\RegistrarController::class, 'sync'])->name('admin.registrants.registrar.sync');
    });

    /**
     * Admin registrars (plugin) interface routes.
     *
     * Prefix: /admin/registrars
     */
    Route::group(['prefix' => 'registrars'], function () {
        Route::get('/', [Admin\RegistrarsController::class, 'index'])->name('admin.registrars');
        Route::get('/create', [Admin\RegistrarsController::class, 'create'])->name('admin.registrars.create');
        Route::post('/create', [Admin\RegistrarsController::class, 'store'])->name('admin.registrars.store');
        Route::get('/{registrar}/edit', [Admin\RegistrarsController::class, 'edit'])->name('admin.registrars.edit');
        Route::put('/{registrar}/edit', [Admin\RegistrarsController::class, 'update'])->name('admin.registrars.update');
        Route::post('/{registrar}/test', [Admin\RegistrarsController::class, 'testConnection'])->name('admin.registrars.test');
        Route::delete('/{registrar}', [Admin\RegistrarsController::class, 'destroy'])->name('admin.registrars.destroy');
    });

    /**
     * Admin gateways interface routes.
     *
     * Prefix: /admin/gateways
     */
    Route::group(['prefix' => 'gateways'], function () {
        Route::get('/', [Admin\GatewaysController::class, 'index'])->name('admin.gateways');
        Route::get('/create', [Admin\GatewaysController::class, 'create'])->name('admin.gateways.create');
        Route::post('/create', [Admin\GatewaysController::class, 'store'])->name('admin.gateways.store');
        Route::get('/{gateway}/edit', [Admin\GatewaysController::class, 'edit'])->name('admin.gateways.edit');
        Route::put('/{gateway}/edit', [Admin\GatewaysController::class, 'update'])->name('admin.gateways.update');
        Route::delete('/{gateway}', [Admin\GatewaysController::class, 'destroy'])->name('admin.gateways.destroy');
    });

    /**
     * Admin modules interface routes.
     *
     * Prefix: /admin/modules
     */
    Route::group(['prefix' => 'modules'], function () {
        Route::get('/', [Admin\ModulesController::class, 'index'])->name('admin.modules');
        Route::get('/create', [Admin\ModulesController::class, 'create'])->name('admin.modules.create');
        Route::post('/create', [Admin\ModulesController::class, 'store'])->name('admin.modules.store');
        Route::get('/{module}/edit', [Admin\ModulesController::class, 'edit'])->name('admin.modules.edit');
        Route::put('/{module}/edit', [Admin\ModulesController::class, 'update'])->name('admin.modules.update');
        Route::delete('/{module}', [Admin\ModulesController::class, 'destroy'])->name('admin.modules.destroy');
    });

    /**
     * Admin settings interface routes.
     *
     * Prefix: /admin/settings
     */
    Route::group(['prefix' => 'settings'], function () {
        Route::get('/', [Admin\SettingsController::class, 'index'])->name('admin.settings');

        /**
         * Admin general settings interface routes.
         *
         * Prefix: /admin/settings/general
         */
        Route::group(['prefix' => 'general'], function () {
            Route::get('/', [Settings\General\CompanyController::class, 'index'])->name('admin.settings.general.company');
            Route::patch('/', [Settings\General\CompanyController::class, 'update'])->name('admin.settings.general.company.update');
            Route::get('/ordering', [Settings\General\OrderingController::class, 'index'])->name('admin.settings.general.ordering');
            Route::patch('/ordering', [Settings\General\OrderingController::class, 'update'])->name('admin.settings.general.ordering.update');
            Route::get('/service', [Settings\General\ServiceController::class, 'index'])->name('admin.settings.general.service');
            Route::patch('/service', [Settings\General\ServiceController::class, 'update'])->name('admin.settings.general.service.update');
            Route::get('/domain', [Settings\General\DomainController::class, 'index'])->name('admin.settings.general.domain');
            Route::patch('/domain', [Settings\General\DomainController::class, 'update'])->name('admin.settings.general.domain.update');
            Route::get('/invoice', [Settings\General\InvoiceController::class, 'index'])->name('admin.settings.general.invoice');
            Route::patch('/invoice', [Settings\General\InvoiceController::class, 'update'])->name('admin.settings.general.invoice.update');
            Route::get('/credit', [Settings\General\CreditController::class, 'index'])->name('admin.settings.general.credit');
            Route::patch('/credit', [Settings\General\CreditController::class, 'update'])->name('admin.settings.general.credit.update');
            Route::get('/term', [Settings\General\TermController::class, 'index'])->name('admin.settings.general.term');
            Route::patch('/term', [Settings\General\TermController::class, 'update'])->name('admin.settings.general.term.update');
            Route::get('/social', [Settings\General\SocialController::class, 'index'])->name('admin.settings.general.social');
            Route::patch('/social', [Settings\General\SocialController::class, 'update'])->name('admin.settings.general.social.update');
            Route::get('/misc', [Settings\General\MiscController::class, 'index'])->name('admin.settings.general.misc');
            Route::patch('/misc', [Settings\General\MiscController::class, 'update'])->name('admin.settings.general.misc.update');
        });

        /**
         * Admin mail settings interface routes.
         *
         * Prefix: /admin/settings/mail
         */
        Route::group(['prefix' => 'mail'], function () {
            Route::get('/', [Settings\Mail\MailerController::class, 'index'])->name('admin.settings.mail.mailer');
            Route::put('/', [Settings\Mail\MailerController::class, 'update'])->name('admin.settings.mail.mailer.update');
            Route::post('/test', [Settings\Mail\MailerController::class, 'test'])->name('admin.settings.mail.mailer.test');
            Route::get('/notification', [Settings\Mail\NotificationController::class, 'index'])->name('admin.settings.mail.notification');
            Route::get('/notification/{notification}/edit', [Settings\Mail\NotificationController::class, 'edit'])->name('admin.settings.mail.notification.edit');
            Route::put('/notification/{notification}/edit', [Settings\Mail\NotificationController::class, 'update'])->name('admin.settings.mail.notification.update');
        });

        /**
         * Admin authentication settings interface routes.
         *
         * Prefix: /admin/settings/auth
         */
        Route::group(['prefix' => 'auth'], function () {
            Route::get('/', [Settings\Auth\UserController::class, 'index'])->name('admin.settings.auth.user');
            Route::patch('/', [Settings\Auth\UserController::class, 'update'])->name('admin.settings.auth.user.update');
            Route::get('/social', [Settings\Auth\SocialController::class, 'index'])->name('admin.settings.auth.social');
            Route::patch('/social', [Settings\Auth\SocialController::class, 'update'])->name('admin.settings.auth.social.update');
        });

        /**
         * Admin captcha settings interface routes.
         *
         * Prefix: /admin/settings/captcha
         */
        Route::group(['prefix' => 'captcha'], function () {
            Route::get('/', [Settings\Captcha\ProviderController::class, 'index'])->name('admin.settings.captcha.provider');
            Route::patch('/', [Settings\Captcha\ProviderController::class, 'update'])->name('admin.settings.captcha.provider.update');
            Route::get('/placement', [Settings\Captcha\PlacementController::class, 'index'])->name('admin.settings.captcha.placement');
            Route::patch('/placement', [Settings\Captcha\PlacementController::class, 'update'])->name('admin.settings.captcha.placement.update');
        });

        
        /**
         * Admin role and permission settings interface routes.
         *
         * Prefix: /admin/settings/roles
         */
        Route::group(['prefix' => 'roles'], function () {
            Route::get('/', [Settings\RoleController::class, 'index'])->name('admin.settings.roles');
            Route::get('/create', [Settings\RoleController::class, 'create'])->name('admin.settings.roles.create');
            Route::post('/', [Settings\RoleController::class, 'store'])->name('admin.settings.roles.store');
            Route::get('/{role}/edit', [Settings\RoleController::class, 'edit'])->name('admin.settings.roles.edit');
            Route::put('/{role}', [Settings\RoleController::class, 'update'])->name('admin.settings.roles.update');
            Route::delete('/{role}', [Settings\RoleController::class, 'destroy'])->name('admin.settings.roles.destroy');
        });

        /**
         * Admin currency settings interface routes.
         *
         * Prefix: /admin/settings/currency
         */
        Route::group(['prefix' => 'currencies'], function () {
            Route::get('/', [Settings\CurrencyController::class, 'index'])->name('admin.settings.currencies');
            Route::get('/create', [Settings\CurrencyController::class, 'create'])->name('admin.settings.currencies.create');
            Route::post('/', [Settings\CurrencyController::class, 'store'])->name('admin.settings.currencies.store');
            Route::get('/{currency}/edit', [Settings\CurrencyController::class, 'edit'])->name('admin.settings.currencies.edit');
            Route::post('/{currency}', [Settings\CurrencyController::class, 'update'])->name('admin.settings.currencies.update');
            Route::delete('/{currency}', [Settings\CurrencyController::class, 'destroy'])->name('admin.settings.currencies.destroy');
        });

        /**
         * Admin tax settings interface routes.
         *
         * Prefix: /admin/settings/taxes
         */
        Route::group(['prefix' => 'taxes'], function () {
            Route::get('/', [Settings\TaxController::class, 'index'])->name('admin.settings.taxes');
            Route::get('/create', [Settings\TaxController::class, 'create'])->name('admin.settings.taxes.create');
            Route::post('/', [Settings\TaxController::class, 'store'])->name('admin.settings.taxes.store');
            Route::get('/{tax}/edit', [Settings\TaxController::class, 'edit'])->name('admin.settings.taxes.edit');
            Route::put('/{tax}', [Settings\TaxController::class, 'update'])->name('admin.settings.taxes.update');
            Route::delete('/{tax}', [Settings\TaxController::class, 'destroy'])->name('admin.settings.taxes.destroy');
        });

        /**
         * Admin punishment settings interface routes.
         *
         * Prefix: /admin/settings/punishments
         */
        Route::group(['prefix' => 'punishments'], function () {
            Route::get('/', [Settings\PunishmentController::class, 'index'])->name('admin.settings.punishments');
            Route::get('/create', [Settings\PunishmentController::class, 'create'])->name('admin.settings.punishments.create');
            Route::post('/', [Settings\PunishmentController::class, 'store'])->name('admin.settings.punishments.store');
            Route::delete('/{punishment}', [Settings\PunishmentController::class, 'destroy'])->name('admin.settings.punishments.destroy');
        });

        /**
         * Admin ticket settings interface routes.
         *
         * Prefix: /admin/settings/ticket
         */
        Route::group(['prefix' => 'ticket'], function () {
            Route::get('/', [Settings\Ticket\TicketingController::class, 'index'])->name('admin.settings.ticket.ticketing');
            Route::patch('/', [Settings\Ticket\TicketingController::class, 'update'])->name('admin.settings.ticket.ticketing.update');
            Route::get('/piping', [Settings\Ticket\PipingController::class, 'index'])->name('admin.settings.ticket.piping');
            Route::patch('/piping', [Settings\Ticket\PipingController::class, 'update'])->name('admin.settings.ticket.piping.update');
            Route::get('/notify', [Settings\Ticket\NotifyController::class, 'index'])->name('admin.settings.ticket.notify');
            Route::patch('/notify', [Settings\Ticket\NotifyController::class, 'update'])->name('admin.settings.ticket.notify.update');
        });

        /**
         * Admin ticket settings interface routes.
         *
         * Prefix: /admin/settings/ticket
         */
        Route::group(['prefix' => 'automation'], function () {
            Route::get('/', [Settings\Automation\SchedulingController::class, 'index'])->name('admin.settings.automation.scheduling'); 
            Route::patch('/', [Settings\Automation\SchedulingController::class, 'update'])->name('admin.settings.automation.scheduling.update'); 
            Route::get('/billing', [Settings\Automation\BillingController::class, 'index'])->name('admin.settings.automation.billing'); 
            Route::patch('/billing', [Settings\Automation\BillingController::class, 'update'])->name('admin.settings.automation.billing.update'); 
            Route::get('/service', [Settings\Automation\ServiceController::class, 'index'])->name('admin.settings.automation.service'); 
            Route::patch('/service', [Settings\Automation\ServiceController::class, 'update'])->name('admin.settings.automation.service.update'); 
            Route::get('/ticket', [Settings\Automation\TicketController::class, 'index'])->name('admin.settings.automation.ticket'); 
            Route::patch('/ticket', [Settings\Automation\TicketController::class, 'update'])->name('admin.settings.automation.ticket.update'); 
        });

        /**
         * Admin API settings interface routes.
         *
         * Prefix: /admin/settings/api
         */
        Route::group(['prefix' => 'api'], function () {
            Route::get('/', [Settings\ApiController::class, 'index'])->name('admin.settings.api');
            Route::get('/create', [Settings\ApiController::class, 'create'])->name('admin.settings.api.create');
            Route::post('/', [Settings\ApiController::class, 'store'])->name('admin.settings.api.store');
            Route::post('/{token}/regenerate', [Settings\ApiController::class, 'regenerate'])->name('admin.settings.api.regenerate');
            Route::delete('/{token}', [Settings\ApiController::class, 'destroy'])->name('admin.settings.api.destroy');
        });
    });

    /**
     * Admin plugins interface routes.
     *
     * Prefix: /admin/plugins
     */
    Route::group(['prefix' => 'plugins'], function () {
        Route::get('/', [Admin\PluginsController::class, 'index'])->name('admin.plugins');
        Route::post('/install', [Admin\PluginsController::class, 'install'])->name('admin.plugins.install');
        Route::post('/{identifier}/update', [Admin\PluginsController::class, 'update'])->name('admin.plugins.update');
        Route::delete('/{identifier}/uninstall', [Admin\PluginsController::class, 'uninstall'])->name('admin.plugins.uninstall');
    });

    /**
     * Admin themes interface routes.
     *
     * Prefix: /admin/themes
     */
    Route::group(['prefix' => 'themes'], function () {
        Route::get('/', [Admin\ThemesController::class, 'index'])->name('admin.themes');
        Route::post('/install', [Admin\ThemesController::class, 'install'])->name('admin.themes.install');
        Route::post('/{theme}/update', [Admin\ThemesController::class, 'update'])->name('admin.themes.update');
        Route::delete('/{theme}/uninstall', [Admin\ThemesController::class, 'uninstall'])->name('admin.themes.uninstall');

        Route::post('/activate', [Admin\ThemesController::class, 'activate'])->name('admin.themes.activate');

        Route::get('/{theme}/config', [Admin\Themes\ConfigController::class, 'index'])->name('admin.themes.config');
        Route::post('/{theme}/config', [Admin\Themes\ConfigController::class, 'update'])->name('admin.themes.config.update');
    });

    /**
     * Admin automations interface routes.
     *
     * Prefix: /admin/automations
     */
    Route::group(['prefix' => 'automations'], function () {
        Route::get('/', [Admin\AutomationsController::class, 'index'])->name('admin.automations');
    });

    /**
     * Admin tasks interface routes.
     *
     * Prefix: /admin/tasks
     */
    Route::group(['prefix' => 'tasks'], function () {
        Route::get('/', [Admin\TasksController::class, 'index'])->name('admin.tasks');
        Route::post('/{task}/retry', [Admin\TasksController::class, 'retry'])->name('admin.tasks.retry');
        Route::post('/{task}/dismiss', [Admin\TasksController::class, 'dismiss'])->name('admin.tasks.dismiss');
    });

    /**
     * Admin audits interface routes.
     *
     * Prefix: /admin/audits
     */
    Route::group(['prefix' => 'audits'], function () {
        Route::get('/', [Admin\AuditsController::class, 'index'])->name('admin.audits');

        /**
         * Admin email audits interface routes.
         *
         * Prefix: /admin/audits/email
         */
        Route::group(['prefix' => 'email'], function () {
            Route::get('/', [Audits\EmailController::class, 'index'])->name('admin.audits.email');
            Route::get('/{id}', [Audits\EmailController::class, 'show'])->name('admin.audits.email.show');
            Route::get('/{id}/preview', [Audits\EmailController::class, 'preview'])->name('admin.audits.email.preview');
            Route::post('/export', [Audits\EmailController::class, 'export'])->name('admin.audits.email.export');
            Route::post('/clear', [Audits\EmailController::class, 'clear'])->name('admin.audits.email.clear');
        });

        /**
         * Admin user audits interface routes.
         *
         * Prefix: /admin/audits/user
         */
        Route::group(['prefix' => 'user'], function () {
            Route::get('/', [Audits\UserController::class, 'index'])->name('admin.audits.user');
            Route::post('/export', [Audits\UserController::class, 'export'])->name('admin.audits.user.export');
        });

        /**
         * Admin system audits interface routes.
         *
         * Prefix: /admin/audits/system
         */
        Route::group(['prefix' => 'system'], function () {
            Route::get('/', [Audits\SystemController::class, 'index'])->name('admin.audits.system');
            Route::get('/{id}', [Audits\SystemController::class, 'show'])->name('admin.audits.system.show');
            Route::post('/export', [Audits\SystemController::class, 'export'])->name('admin.audits.system.export');
            Route::post('/clear', [Audits\SystemController::class, 'clear'])->name('admin.audits.system.clear');
        });
    });

});
