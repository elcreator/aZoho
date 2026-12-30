<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho;

use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\ProvidesDocumentFile;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderStatusHistoryInterface;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aZoho\Connections\ZohoConnectionSource;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Console\ConnectionsSyncCommand;
use Elcreator\aZoho\Console\CorrectionsBackfillCommand;
use Elcreator\aZoho\Console\CreditNotesScanCommand;
use Elcreator\aZoho\Console\InvoiceExportCommand;
use Elcreator\aZoho\Console\IssuerCommand;
use Elcreator\aZoho\Console\MappingsExportCommand;
use Elcreator\aZoho\Console\MappingsImportCommand;
use Elcreator\aZoho\Console\MetadataCommand;
use Elcreator\aZoho\Console\PollCommand;
use Elcreator\aZoho\Console\RefundQueueCommand;
use Elcreator\aZoho\Console\RefundReportCommand;
use Elcreator\aZoho\Contacts\ContactResolver;
use Elcreator\aZoho\Contacts\CustomerLinks;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Delivery\InvoiceDelivery;
use Elcreator\aZoho\Differences\DifferenceAcceptor;
use Elcreator\aZoho\Differences\InvoiceLedger;
use Elcreator\aZoho\Differences\ZohoReconciliationSource;
use Elcreator\aZoho\Http\KernelThrottleStore;
use Elcreator\aZoho\Http\ThrottleStore;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceCanceller;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Invoices\InvoiceMails;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Invoices\ZohoMailFiles;
use Elcreator\aZoho\Invoices\ZohoMailSender;
use Elcreator\aZoho\Items\ItemResolver;
use Elcreator\aZoho\Issuer\AnswerWatch;
use Elcreator\aZoho\Issuer\OrderClaims;
use Elcreator\aZoho\Issuer\OrderInvoices;
use Elcreator\aZoho\Issuer\ZohoIssuer;
use Elcreator\aZoho\Jobs\InvoicePdfJob;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Jobs\PushJob;
use Elcreator\aZoho\Jobs\StatusJob;
use Elcreator\aZoho\Manager\RefundsPanel;
use Elcreator\aZoho\Manager\ZohoTab;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\MappingExporter;
use Elcreator\aZoho\Mappings\MappingImporter;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\OAuth\OAuthStates;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Organization\OrganizationClaims;
use Elcreator\aZoho\Organization\OrganizationService;
use Elcreator\aZoho\Payments\ExternalMoney;
use Elcreator\aZoho\Payments\MoneyDecisions;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Payments\PaymentImporter;
use Elcreator\aZoho\Payments\PaymentMethodCodes;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Readiness\DeliveryCharges;
use Elcreator\aZoho\Readiness\ReadinessChecker;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\CreditNoteBuilder;
use Elcreator\aZoho\Refunds\CorrectionBackfill;
use Elcreator\aZoho\Refunds\CreditNoteDiscovery;
use Elcreator\aZoho\Refunds\RefundBacklog;
use Elcreator\aZoho\Refunds\CreditNoteDocuments;
use Elcreator\aZoho\Refunds\LedgerCorrections;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Review\ZohoReviewSource;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\EdgeBypass;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Support\SoftEvents;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Tax\MappedTaxResolver;
use Elcreator\aZoho\Tax\OrderTaxes;
use Elcreator\aZoho\Tax\TaxContextFactory;
use Elcreator\aZoho\Tax\TaxDecisionValidator;
use Elcreator\aZoho\Tax\TaxResolverInterface;
use EvolutionCMS\ServiceProvider;
use Illuminate\Http\Client\Factory;

/**
 * Registers aZoho with Evolution CMS. The package depends on the aFina kernel only: it boots
 * without sCommerce, without any Finance provider and without core task classes, and does no
 * network or database work while registering. Services are resolved lazily.
 */
class aZohoServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aZoho';
    public const VERSION = '0.1.0';
    /**
     * Menu icons, best first: Tabler names need their SVG in the installed blade-tabler-icons, the
     * last one is Font Awesome 5 for a manager without them (3.6 no longer loads Font Awesome).
     */
    public const MODULE_ICONS = ['tabler-file-invoice', 'tabler-receipt', 'fa fa-file-invoice-dollar'];

    public function register(): void
    {
        $this->mergePackageConfig();

        $this->app->bindIf(ThrottleStore::class, static fn ($app) => new KernelThrottleStore($app->make(ConnectionRepository::class)));
        $this->app->singleton(ZohoConnections::class, static fn ($app) => new ZohoConnections($app->make(ConnectionRepository::class)));
        $this->app->singleton(ZohoClientFactory::class, static fn ($app) => new ZohoClientFactory(
            $app->make(ConnectionRepository::class),
            $app->make(Factory::class),
            $app->make(ThrottleStore::class),
            self::package($app),
            null,
            $app->bound('log') ? $app->make('log') : null,
        ));
        // The Zoho kind in aFina's connection screen, commands and agent tools (aFina K36).
        if (self::enabled($this->app)) {
            $this->app->afterResolving(ConnectionSources::class, static fn (ConnectionSources $sources, $app) => $sources->add(
                ZohoConnectionSource::make($app->make(ConnectionRepository::class), static fn () => $app->make(ZohoClientFactory::class)),
            ));
        }
        $this->app->singleton(OAuthStates::class, static fn () => new OAuthStates());
        $this->app->singleton(SiteUrls::class, static fn () => new SiteUrls());
        $this->app->singleton(ManagerAccess::class, static fn () => new ManagerAccess());
        $this->app->singleton(OAuthService::class, static fn ($app) => new OAuthService(
            $app->make(ZohoConnections::class),
            $app->make(ZohoClientFactory::class),
            $app->make(OAuthStates::class),
            $app->make(SiteUrls::class),
            $app->bound('log') ? $app->make('log') : null,
            $app->make(OrganizationClaims::class),
        ));
        $this->app->singleton(OrganizationClaims::class, static fn ($app) => new OrganizationClaims(
            $app->make(ZohoConnections::class),
            $app->make(ZohoClientFactory::class)->clock(),
        ));
        $this->app->singleton(OrganizationService::class, static fn ($app) => new OrganizationService(
            $app->make(ZohoConnections::class),
            $app->make(ZohoClientFactory::class),
            $app->make(OrganizationClaims::class),
        ));
        $this->app->singleton(Mappings::class, static fn ($app) => new Mappings($app->make(MappingRepository::class)));
        $this->app->singleton(ZohoOperations::class, static fn ($app) => new ZohoOperations($app->make(OperationRunner::class)));
        $this->app->singleton(OrderSource::class, static fn () => new OrderSource());
        $this->app->singleton(ConnectionRouter::class, static fn ($app) => new ConnectionRouter(
            $app->make(ZohoConnections::class),
            $app->make(Mappings::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(OrderInvoices::class),
            $app->make(OrderSource::class),
        ));
        $this->registerIssuer();
        foreach ([ContactResolver::class, ItemResolver::class] as $resolver) {
            $this->app->singleton($resolver, static fn ($app) => new $resolver(
                $app->make(ZohoClientFactory::class),
                $app->make(ExternalReferenceRepository::class),
                $app->make(Mappings::class),
                $app->make(ZohoOperations::class),
                self::package($app),
            ));
        }
        $this->app->singleton(CustomerLinks::class, static fn ($app) => new CustomerLinks(
            $app->make(ContactResolver::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(OrderSource::class),
            $app->make(ZohoClientFactory::class),
            $app->make(Reviews::class),
            self::package($app),
        ));
        // The only tax customization point (§13.1): a project binding, before or after this one, wins.
        $this->app->singletonIf(TaxResolverInterface::class, static fn ($app) => new MappedTaxResolver(
            $app->make(ZohoConnections::class),
            $app->make(Mappings::class),
            self::package($app),
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(OrderTaxes::class, static fn ($app) => new OrderTaxes(
            $app->make(TaxResolverInterface::class),
            new TaxContextFactory($app->make(Mappings::class), self::package($app)),
            new TaxDecisionValidator(self::package($app), $app->make(ZohoClientFactory::class)->clock()),
        ));
        $this->registerInvoices();
        $this->app->singleton(ReadinessChecker::class, static fn ($app) => new ReadinessChecker(
            $app->make(ZohoConnections::class),
            $app->make(Mappings::class),
            $app->make(TaxResolverInterface::class),
            new PaymentMethodCodes($app),
            new DeliveryCharges(),
            self::package($app),
            $app->make(ZohoClientFactory::class)->clock(),
            static fn (): bool => self::buyerMails($app) !== null,
        ));
        if (self::enabled($this->app)) {
            $this->whenResolved(JobHandlerRegistry::class, static fn (JobHandlerRegistry $jobs) => self::registerJobs($jobs));
        }
        $this->app->singleton(MappingExporter::class, static fn ($app) => new MappingExporter($app->make(Mappings::class), $app->make(ZohoConnections::class)));
        $this->app->singleton(MappingImporter::class, static fn ($app) => new MappingImporter($app->make(Mappings::class), $app->make(ZohoConnections::class)));
    }

    /** Zoho among the invoicing services aFina chooses from, one for each order. */
    private function registerIssuer(): void
    {
        $issuers = static fn ($app) => static fn (): DocumentIssuers => $app->make(DocumentIssuers::class);

        $this->app->singleton(OrderInvoices::class, static fn ($app) => new OrderInvoices($app->make(ExternalReferenceRepository::class), new OperationQueries()));
        $this->app->singleton(ZohoIssuer::class, static fn ($app) => new ZohoIssuer($app->make(ZohoConnections::class), $app->make(ConnectionRouter::class), $app->make(OrderInvoices::class)));
        $this->app->singleton(OrderClaims::class, static fn ($app) => new OrderClaims($app->make(ZohoIssuer::class), $issuers($app), static fn (): IssuerRegistry => $app->make(IssuerRegistry::class)));
        $this->app->singleton(AnswerWatch::class, static fn ($app) => new AnswerWatch($app->make(ZohoConnections::class), $app->make(Mappings::class), $app->make(CheckpointRepository::class), $issuers($app)));

        if (self::enabled($this->app)) {
            $this->whenResolved(IssuerRegistry::class, static fn (IssuerRegistry $registry, $app) => $registry->register($app->make(ZohoIssuer::class)));
        }
    }

    /** aFina's ledger of e-mails to buyers; null on an aFina before 0.1.91. */
    private static function buyerMails($app): ?BuyerMails
    {
        return $app->bound(BuyerMails::class) ? $app->make(BuyerMails::class) : null;
    }

    private static function registerJobs(JobHandlerRegistry $jobs): void
    {
        $jobs->register(MetadataJob::TYPE, MetadataJob::class);
        $jobs->register(StatusJob::TYPE, StatusJob::class);
        $jobs->register(PushJob::TYPE, PushJob::class);
        $jobs->register(InvoicePdfJob::TYPE, InvoicePdfJob::class);
    }

    /** Invoice export (§14): lazy services, and the consumers of the connections that export. */
    private function registerInvoices(): void
    {
        $this->app->singleton(InvoiceTrigger::class, static fn ($app) => new InvoiceTrigger($app->make(Mappings::class), self::package($app)));
        $this->app->singleton(InvoiceBuilder::class, static fn ($app) => new InvoiceBuilder(
            $app->make(OrderTaxes::class),
            $app->make(ContactResolver::class),
            $app->make(ItemResolver::class),
            $app->make(Mappings::class),
            self::package($app),
            static fn () => $app->bound('events') ? $app->make('events') : null,
        ));
        $this->app->singleton(InvoiceDocuments::class, static fn ($app) => new InvoiceDocuments(
            $app->make(EventPublisher::class),
            $app->make(DocumentRegistry::class),
            $app->make(ZohoClientFactory::class)->clock(),
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(InvoiceLedger::class, static fn ($app) => new InvoiceLedger(
            $app->make(Reconciliation::class),
            $app->make(ReconciliationQueries::class),
            $app->make(InvoiceBuilder::class),
            $app->make(InvoiceDocuments::class),
            $app->make(OrderSource::class),
            $app->make(ExternalReferenceRepository::class),
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(InvoiceExporter::class, static fn ($app) => new InvoiceExporter(
            $app->make(InvoiceBuilder::class),
            $app->make(InvoiceDocuments::class),
            $app->make(ZohoClientFactory::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(ZohoOperations::class),
            $app->make(OrderSource::class),
            self::package($app),
            $app->make(OrderClaims::class),
            $app->make(InvoiceLedger::class),
            // A payment that came before the invoice goes on at once.
            static fn (OrderSnapshot $order) => $app->make(Parking::class)->wake(Consumers::invoiceSubject($order->source, $order->localId)),
            $app->make(InvoiceMails::class),
        ));
        $this->app->singleton(InvoiceMails::class, static fn ($app) => new InvoiceMails(
            static fn (): ?BuyerMails => self::buyerMails($app),
            $app->make(InvoiceDocuments::class),
            $app->make(ZohoOperations::class),
            $app->make(OrderSource::class),
            self::package($app),
            static fn (): ?TaskQueue => $app->bound(TaskQueue::class) ? $app->make(TaskQueue::class) : null,
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(DifferenceAcceptor::class, static fn ($app) => new DifferenceAcceptor(
            $app->make(InvoiceExporter::class),
            $app->make(InvoiceDocuments::class),
            $app->make(OrderSource::class),
            $app->make(ZohoClientFactory::class),
            $app->make(InvoiceLedger::class),
            self::package($app),
        ));
        $this->app->singleton(PaymentRows::class, static fn ($app) => new PaymentRows($app->make(ZohoClientFactory::class)->clock()));
        $this->app->singleton(Reviews::class, static fn ($app) => new Reviews($app->make(ZohoClientFactory::class)->clock()));
        $this->app->singleton(PaymentExporter::class, static fn ($app) => new PaymentExporter(
            $app->make(InvoiceExporter::class),
            $app->make(ZohoClientFactory::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(ZohoOperations::class),
            $app->make(Mappings::class),
            self::package($app),
            $app->make(PaymentRows::class),
        ));
        $this->app->singleton(PaymentImporter::class, static fn ($app) => new PaymentImporter(
            $app->make(PaymentRows::class),
            $app->make(Reviews::class),
            $app->make(InvoiceExporter::class),
            $app->make(OrderSource::class),
            $app->make(ZohoClientFactory::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(ZohoOperations::class),
            static fn (): ?InternalPayments => self::finance($app),
            static fn (OrderSnapshot $order): array => $app->make(PaymentQueries::class)->forOrder($order->localId, $order->environment, $order->source, OrderIdentity::of($order)->localType, PaymentImporter::RECORDS),
            self::package($app),
            $app->bound('log') ? $app->make('log') : null,
            ExternalMoney::make(static fn (string $class) => $app->make($class), $app->make(ExternalReferenceRepository::class)),
            $app->make(CustomerLinks::class),
        ));
        $this->app->singleton(MoneyDecisions::class, static fn ($app) => new MoneyDecisions(
            $app->make(PaymentRows::class),
            $app->make(PaymentImporter::class),
            static fn (string $id): Connection => $app->make(ConnectionRepository::class)->get($id),
            static fn (string $source, string $order) => $app->make(Parking::class)->wake(['source' => $source, 'entity_type' => 'order', 'entity_id' => $order]),
            static function (Connection $connection) use ($app): void {
                if ($app->bound(TaskQueue::class) && $app->make(StatusPoller::class)->wanted($connection) && $app->make(PaymentImporter::class)->mode($connection) !== PaymentImporter::OFF) {
                    $app->make(TaskQueue::class)->enqueue(StatusJob::request($connection));
                }
            },
        ));
        $this->app->singleton(RefundExporter::class, static fn ($app) => new RefundExporter(
            $app->make(InvoiceExporter::class),
            $app->make(PaymentExporter::class),
            new CreditNoteBuilder($app->make(OrderTaxes::class), $app->make(Mappings::class), self::package($app)),
            new CreditNoteDocuments($app->make(DocumentRegistry::class), $app->make(ZohoClientFactory::class)->clock(), $app->bound('log') ? $app->make('log') : null),
            $app->make(ZohoClientFactory::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(ZohoOperations::class),
            self::package($app),
            // The cancellation of the order waits for a settled credit note.
            static fn (OrderSnapshot $order) => $app->make(Parking::class)->wake(['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]),
            $app->make(AccountantRefunds::class),
            $app->make(LedgerCorrections::class),
        ));
        // Null with an aFina without the correction ledger: every caller then goes on without it.
        $this->app->singleton(LedgerCorrections::class, static fn () => LedgerCorrections::make());
        $this->app->singleton(AccountantRefunds::class, static fn ($app) => new AccountantRefunds(
            $app->make(InvoiceExporter::class),
            $app->make(PaymentExporter::class),
            $app->make(InvoiceDocuments::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(Reviews::class),
            $app->make(ZohoClientFactory::class)->clock(),
            $app->make(DocumentRegistry::class),
            // The cancellation of the order waits until credit notes cover its invoice.
            static fn (string $source, string $order) => $app->make(Parking::class)->wake(['source' => $source, 'entity_type' => 'order', 'entity_id' => $order]),
            $app->bound('log') ? $app->make('log') : null,
            $app->make(ConnectionRepository::class),
            $app->make(LedgerCorrections::class),
        ));
        // Bound, not left to the container: it gives an optional class that is not bound its default, null, and the
        // Zoho tab would then have no Refunds view.
        $this->app->singleton(RefundsPanel::class, static fn ($app) => new RefundsPanel($app->make(AccountantRefunds::class), $app->make(RefundExporter::class)));
        $this->app->singleton(RefundBacklog::class, static fn ($app) => new RefundBacklog(
            $app->make(RefundExporter::class),
            $app->make(AccountantRefunds::class),
            static fn (): InvoiceDelivery => $app->make(InvoiceDelivery::class),
        ));
        $this->app->singleton(CorrectionBackfill::class, static fn ($app) => new CorrectionBackfill(
            $app->make(AccountantRefunds::class),
            $app->make(ZohoClientFactory::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(CheckpointRepository::class),
            $app->make(DocumentRegistry::class),
            $app->make(LedgerCorrections::class),
        ));
        $this->app->singleton(CreditNoteDiscovery::class, static fn ($app) => new CreditNoteDiscovery(
            $app->make(RefundExporter::class),
            $app->make(AccountantRefunds::class),
            $app->make(InvoiceExporter::class),
            $app->make(ZohoClientFactory::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(CheckpointRepository::class),
            $app->make(Reviews::class),
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(InvoiceCanceller::class, static fn ($app) => new InvoiceCanceller(
            $app->make(InvoiceExporter::class),
            $app->make(InvoiceDocuments::class),
            $app->make(RefundExporter::class),
            $app->make(ZohoClientFactory::class),
            $app->make(ZohoOperations::class),
            $app->make(InvoiceLedger::class),
            self::package($app),
        ));
        $this->app->singleton(StatusPoller::class, static fn ($app) => new StatusPoller(
            $app->make(InvoiceDocuments::class),
            $app->make(InvoiceExporter::class),
            $app->make(ZohoClientFactory::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(CheckpointRepository::class),
            $app->make(InvoiceLedger::class),
            self::package($app),
            $app->bound('log') ? $app->make('log') : null,
            $app->make(PaymentImporter::class),
            $app->make(CreditNoteDiscovery::class),
            $app->make(InvoiceMails::class),
        ));
        $this->app->singleton(InvoiceDelivery::class, static fn ($app) => new InvoiceDelivery(
            $app->make(ZohoConnections::class),
            $app->make(OrderSource::class),
            $app->make(ConnectionRouter::class),
            $app->make(InvoiceTrigger::class),
            $app->make(InvoiceExporter::class),
            $app->make(PaymentExporter::class),
            $app->make(RefundExporter::class),
            $app->make(InvoiceCanceller::class),
            $app->make(OrderStatusHistoryInterface::class),
            $app->make(OrderClaims::class),
            reviews: $app->make(Reviews::class),
            links: $app->make(CustomerLinks::class),
        ));

        if (!self::enabled($this->app)) {
            return;
        }

        // By name: an older aFina has no such class, and the callback never runs.
        $this->whenResolved(BuyerMailSenders::class, static fn (BuyerMailSenders $senders, $app) => $senders->register(interface_exists(ProvidesDocumentFile::class)
            ? new ZohoMailFiles($app->make(ZohoMailSender::class), $app->make(ZohoConnections::class), $app->make(DocumentQueries::class), $app->make(InvoiceMails::class))
            : $app->make(ZohoMailSender::class)));
        $this->whenResolved(ReconciliationSources::class, static fn (ReconciliationSources $sources, $app) => $sources->get(ZohoConnections::PROVIDER) ?? $sources->add(
            new ZohoReconciliationSource(static fn () => $app->make(InvoiceLedger::class), $app->make(ZohoClientFactory::class), $app->make(ConnectionRepository::class)),
        ));
        $this->whenResolved(ReviewSources::class, static fn (ReviewSources $sources, $app) => $sources->get(PaymentImporter::SOURCE) ?? $sources->add(new ZohoReviewSource(
            static fn () => $app->make(Reviews::class),
            static fn () => $app->make(PaymentRows::class),
            static fn (string $id): bool => $app->make(StatusPoller::class)->wanted($connection = $app->make(ConnectionRepository::class)->get($id))
                && $app->make(PaymentImporter::class)->mode($connection) !== PaymentImporter::OFF,
            static function (string $id) use ($app): void {
                $app->bound(TaskQueue::class) && $app->make(TaskQueue::class)->enqueue(StatusJob::request($app->make(ConnectionRepository::class)->get($id)));
            },
            // Saving a mapping also wakes the deliveries that wait for it.
            static function (string $id, string $payment, string $treatment, string $actor, string $reason) use ($app): void {
                $mappings = $app->make(MappingRepository::class);
                $environment = $app->make(ConnectionRepository::class)->get($id)->environment();
                $row = $mappings->getExact(new MappingQuery(MappingDomains::VOUCHER_TREATMENT, $payment, $id, $environment));
                $mappings->put(new MappingChange(MappingDomains::VOUCHER_TREATMENT, $payment, $treatment, $id, $environment, expectedRevision: $row?->revision,
                    metadata: ['saved_by' => $actor, 'reason' => SecretMask::redact($reason, 200)]));
            },
            static function (string $id, array $details, string $actor, \Closure $close) use ($app): void {
                $connection = $app->make(ConnectionRepository::class)->get($id);
                $app->make(CustomerLinks::class)->relink($connection, $details, $actor, $close);
                // Every delivery held for a customer waits for a mapping, too, also those of the customer's other invoices.
                $app->make(Parking::class)->wake(Consumers::mappingSubject($connection->environment()));
            },
        )));
        // Payments entered in Zoho are captured into Finance as this internal source.
        $this->whenResolved(ProviderRegistry::class, static function (ProviderRegistry $providers, $app): void {
            try {
                $providers->registerInternalSource(PaymentImporter::SOURCE);
            } catch (ProviderException $e) {
                // A payment provider of another package has the id: payments entered in Zoho stay there.
                $app->bound('log') && $app->make('log')->warning('aZoho: payments entered in Zoho cannot be recorded: ' . $e->getMessage());
            }
        });
        // Consumers and their policies go in when the registry is built; the minimiser reads the policies once, so the registry comes first.
        $this->app->beforeResolving(Minimiser::class, static fn (string $abstract, array $parameters, $app) => $app->make(SubscriptionRegistry::class));
        $this->whenResolved(SubscriptionRegistry::class, static function (SubscriptionRegistry $registry, $app): void {
            try {
                if (ConnectionRepository::installed()) {
                    (new Consumers(static fn () => $app->make(InvoiceDelivery::class)))->register($registry, $app['config'], $app->make(ZohoConnections::class)->all());
                }
            } catch (\Throwable $e) {
                // The site keeps working without the integration; the operator sees the error in the log.
                if ($app->bound('log')) {
                    $app->make('log')->error('aZoho: the event consumers are not registered: ' . $e::class, ['exception' => $e]);
                }
            }
        });
        $this->whenResolved(MappingRepository::class, static fn (MappingRepository $mappings, $app) => Consumers::wakeOnMapping($mappings, $app->make(Parking::class)));
    }

    /** Runs now for a service another package resolved before this one registered, else when it is. */
    private function whenResolved(string $abstract, \Closure $callback): void
    {
        if ($this->app->resolved($abstract)) {
            $callback($this->app->make($abstract), $this->app);
        } else {
            $this->app->afterResolving($abstract, $callback);
        }
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');

        // The package holds no data-subject data, so nothing is registered while it is off.
        if (!self::enabled($this->app)) {
            return;
        }

        $this->commands([ConnectionsSyncCommand::class, MetadataCommand::class, MappingsExportCommand::class, MappingsImportCommand::class,
            InvoiceExportCommand::class, PollCommand::class, IssuerCommand::class, RefundReportCommand::class, RefundQueueCommand::class,
            CorrectionsBackfillCommand::class, CreditNotesScanCommand::class]);
        Schedules::everyMinute($this->app, IssuerCommand::NAME);
        $this->schedulePoll();

        if ($this->app->bound('events')) {
            $this->app->make('events')->listen(SoftEvents::COLLECT_BYPASS, new EdgeBypass());
            $this->app->make('events')->listen(MoneyDecisions::EVENT, fn (array $decided) => $this->app->make(MoneyDecisions::class)->handle($decided));
        }

        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/public.php');
        }

        $this->registerManagerTab();

        // Refuses outside the backend; wraps the routes in `mgr` (session, CSRF) and the module ACL.
        if (method_exists($this->app, 'registerRoutingModule')) {
            $this->app->registerRoutingModule(self::NAME, dirname(__DIR__) . '/routes/manager.php', $this->moduleIcon());
        }
    }

    /** The status check of exported invoices (§19.1) in the CMS scheduler; `poll.interval_minutes` = 0 leaves it out. */
    private function schedulePoll(): void
    {
        $minutes = (int) (self::package($this->app)['poll']['interval_minutes'] ?? 15);

        if ($minutes > 0) {
            Schedules::every($this->app, PollCommand::NAME, $minutes);
        }
    }

    /** The Zoho tab of aFina's manager module; nothing on an aFina without package tabs. */
    private function registerManagerTab(): void
    {
        if (!class_exists(PackageTabs::class) || !$this->app->bound(PackageTabs::class)) {
            return;
        }

        try {
            $this->app->make(PackageTabs::class)->register(ZohoTab::KEY, ZohoTab::LABEL, Permissions::VIEW,
                fn (array $filters, Ui $ui): string => $this->app->make(ZohoTab::class)->render($filters, $ui), ZohoTab::FILTERS);
        } catch (\InvalidArgumentException $e) {
            // Another package took the key: the module page goes on leading to aFina's connections.
            if ($this->app->bound('log')) {
                $this->app->make('log')->warning('aZoho: the Zoho tab is not registered: ' . $e->getMessage());
            }
        }
    }

    /** Site overrides win key by key at every depth, so overriding `rate.per_minute` keeps `rate.per_day`. */
    private function mergePackageConfig(): void
    {
        $config = $this->app->make('config');
        $key = 'cms.settings.' . self::NAME;
        $site = $config->get($key, []);

        $config->set($key, self::mergeConfig(require dirname(__DIR__) . '/config/aZoho.php', is_array($site) ? $site : []));
    }

    /**
     * Associative arrays merge recursively; lists and scalars from the site replace the default whole,
     * so a shorter status list or an emptied list does not keep default entries.
     *
     * @param array<array-key, mixed> $defaults
     * @param array<array-key, mixed> $site
     * @return array<array-key, mixed>
     */
    public static function mergeConfig(array $defaults, array $site): array
    {
        foreach ($site as $name => $value) {
            $default = $defaults[$name] ?? null;
            $defaults[$name] = is_array($value) && is_array($default) && $value !== [] && !array_is_list($value) && !array_is_list($default)
                ? self::mergeConfig($default, $value)
                : $value;
        }

        return $defaults;
    }

    /** aFina Finance when it is installed and takes payments of Zoho. */
    private static function finance($app): ?InternalPayments
    {
        return $app->bound(InternalPayments::class) && $app->bound(ProviderRegistry::class) && $app->make(ProviderRegistry::class)->hasInternalSource(PaymentImporter::SOURCE)
            ? $app->make(InternalPayments::class) : null;
    }

    private static function enabled($app): bool
    {
        return (bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', true);
    }

    /** @return array<string, mixed> `cms.settings.aZoho` */
    private static function package($app): array
    {
        $package = $app['config']->get('cms.settings.' . self::NAME, []);

        return is_array($package) ? $package : [];
    }

    /** The first of MODULE_ICONS the manager can draw: `svg()` throws on a Tabler name the installed set lacks. */
    protected function moduleIcon(): string
    {
        $dir = function_exists('svg') ? $this->tablerSvgDir() : null;
        foreach (self::MODULE_ICONS as $icon) {
            if (!str_starts_with($icon, 'tabler-')) {
                return $icon;
            }
            if ($dir !== null && is_file($dir . '/' . substr($icon, 7) . '.svg')) {
                return $icon;
            }
        }

        return 'fa fa-cube';
    }

    protected function tablerSvgDir(): ?string
    {
        $package = 'secondnetwork/blade-tabler-icons';
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
            return null;
        }
        $path = \Composer\InstalledVersions::getInstallPath($package);

        return $path === null ? null : $path . '/resources/svg';
    }
}
