<?php
/**
 * Sentry SDK adapter: the only Monitoring class (besides WpHttpClient) that touches `Sentry\…`.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use InvalidArgumentException;
use Sentry\Breadcrumb;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventType;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;
use Sentry\Metrics\Types\CounterMetric;
use Sentry\Metrics\Types\DistributionMetric;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\MonitorScheduleUnit;
use Sentry\Options;
use Sentry\Severity;
use Sentry\Stacktrace;
use Sentry\State\Hub;
use Sentry\State\Scope;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Unit;

/**
 * Owns a private Sentry client and Hub. Nothing here reads or replaces the SDK's global hub
 * (`SentrySdk`), installs PHP handlers or uses the SDK's global log aggregator, so a site that
 * runs its own Sentry setup is left alone. Every payload passes the Redactor before it is sent;
 * when redaction fails the payload is dropped and the failure is rethrown to Monitor.
 */
final class SentryBackend implements Backend {

	/**
	 * Logs kept between flushes; older ones are dropped first.
	 */
	public const MAX_BUFFERED_LOGS = 100;

	private const LOG_LEVELS = array(
		'trace'   => 'trace',
		'debug'   => 'debug',
		'info'    => 'info',
		'warn'    => 'warn',
		'warning' => 'warn',
		'error'   => 'error',
		'fatal'   => 'fatal',
	);

	private const CHECK_IN_STATUSES = array(
		'in_progress' => 'inProgress',
		'ok'          => 'ok',
		'error'       => 'error',
	);

	private const SCHEDULE_UNITS = array( 'minute', 'hour', 'day', 'week', 'month', 'year' );

	/**
	 * Span statuses Monitor callers may pass; anything else becomes `unknown_error`.
	 */
	private const SPAN_STATUSES = array(
		'ok'                  => 'ok',
		'internal_error'      => 'internalError',
		'unavailable'         => 'unavailable',
		'unknown_error'       => 'unknownError',
		'unauthenticated'     => 'unauthenticated',
		'permission_denied'   => 'permissionDenied',
		'not_found'           => 'notFound',
		'already_exists'      => 'alreadyExists',
		'failed_precondition' => 'failedPrecondition',
		'resource_exhausted'  => 'resourceExhausted',
		'unimplemented'       => 'unimplemented',
		'deadline_exceeded'   => 'deadlineExceeded',
		'invalid_argument'    => 'invalidArgument',
	);

	/**
	 * Plugin-owned hub; never registered as the SDK's current hub.
	 *
	 * @var Hub
	 */
	private Hub $hub;

	/**
	 * Redactor for the payload being captured (base redactor plus the known values of the call).
	 *
	 * @var Redactor
	 */
	private Redactor $active;

	/**
	 * Failure raised by a before_send* callback during the current capture.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $scrub_failure = null;

	/**
	 * Open transaction, if any.
	 *
	 * @var Transaction|null
	 */
	private ?Transaction $transaction = null;

	/**
	 * Whether the open transaction is held until send_deferred() instead of sent when it closes.
	 *
	 * @var bool
	 */
	private bool $transaction_deferred = false;

	/**
	 * Metrics waiting to be sent.
	 *
	 * @var MetricBuffer
	 */
	private MetricBuffer $metrics;

	/**
	 * Closed deferred transactions waiting for send_deferred().
	 *
	 * @var DeferredTransactions
	 */
	private DeferredTransactions $deferred;

	/**
	 * Known values of the buffered metrics, applied to the trace metadata of the metric envelope.
	 *
	 * @var list<string>
	 */
	private array $metric_known = array();

	/**
	 * Buffered logs, oldest first.
	 *
	 * @var list<Log>
	 */
	private array $logs = array();

	/**
	 * Known values seen while the open transaction was open. Its name and op travel in the trace
	 * context and dynamic sampling context of every later payload, so all of them apply.
	 *
	 * @var list<string>
	 */
	private array $trace_known = array();

	/**
	 * Known values of the buffered logs, applied to the trace metadata of the log envelope.
	 *
	 * @var list<string>
	 */
	private array $log_known = array();

	/**
	 * Identifier-preserving redaction of trace contexts and the dynamic sampling context.
	 *
	 * @var TraceRedaction
	 */
	private TraceRedaction $trace_redaction;

	/**
	 * Builds the isolated client and hub.
	 *
	 * @param MonitoringConfig         $config   Active configuration.
	 * @param Redactor                 $redactor Redactor applied to every payload.
	 * @param HttpClientInterface|null $http     HTTP client; WpHttpClient by default.
	 * @throws InvalidArgumentException When the configuration has no DSN.
	 */
	public function __construct(
		private readonly MonitoringConfig $config,
		private readonly Redactor $redactor,
		?HttpClientInterface $http = null
	) {
		if ( null === $config->dsn ) {
			throw new InvalidArgumentException( 'Monitoring needs a DSN.' );
		}

		$this->active   = $redactor;
		$this->metrics  = new MetricBuffer();
		$this->deferred = new DeferredTransactions();
		$client         = ( new ClientBuilder( new Options( $this->options( $config->dsn, $http ?? new WpHttpClient() ) ) ) )->getClient();
		$this->hub      = new Hub( $client );
		$site           = $config->site;

		$this->trace_redaction = new TraceRedaction(
			array(
				'release'     => $config->release,
				'environment' => $config->environment,
				'public_key'  => (string) $client->getOptions()->getDsn()?->getPublicKey(),
			)
		);

		// Log and metric envelopes skip every before_send* callback, but their trace header (dynamic sampling
		// context, with the open transaction's name) is set by the scope; this processor masks it.
		$scrub_logs = fn( Event $event ): ?Event => in_array( $event->getType(), array( EventType::logs(), EventType::metrics() ), true ) ? $this->scrub_logs_event( $event ) : $event;
		$this->hub->configureScope(
			static function ( Scope $scope ) use ( $site, $scrub_logs ): void {
				$scope->setTag( 'site', $site );
				$scope->addEventProcessor( $scrub_logs );
			}
		);
	}

	/**
	 * Reports an exception as an issue.
	 *
	 * @param \Throwable                          $e     Exception to report.
	 * @param array<string, mixed>                $tags  Event tags.
	 * @param array<int, string>                  $known Known personal values to mask.
	 * @param array<string, array<string, mixed>> $contexts    Context blocks by name.
	 * @param string                              $level       Sentry severity.
	 * @param array<int, string>                  $fingerprint Grouping fingerprint.
	 */
	public function capture_exception( \Throwable $e, array $tags, array $known, array $contexts, string $level, array $fingerprint ): ?string {
		$severity = new Severity( $level );

		return $this->capture( $tags, $fingerprint, $known, $contexts, fn(): ?\Sentry\EventId => $this->hub->captureException( $e ), $severity );
	}

	/**
	 * Reports a message as an issue.
	 *
	 * @param string                              $msg         Message.
	 * @param string                              $level       Sentry severity.
	 * @param array<string, mixed>                $tags        Event tags.
	 * @param array<int, string>                  $fingerprint Grouping fingerprint.
	 * @param array<int, string>                  $known       Known personal values to mask.
	 * @param array<string, array<string, mixed>> $contexts Context blocks by name.
	 */
	public function capture_message( string $msg, string $level, array $tags, array $fingerprint, array $known, array $contexts ): ?string {
		$severity = new Severity( $level );

		return $this->capture( $tags, $fingerprint, $known, $contexts, fn(): ?\Sentry\EventId => $this->hub->captureMessage( $msg, $severity ) );
	}

	/**
	 * Opens a transaction; an open one is closed first.
	 *
	 * Name and op are masked before the SDK copies them into the trace context and the dynamic
	 * sampling context, with the known values of now (the transaction is sent later).
	 *
	 * @param string             $name  Transaction name.
	 * @param string             $op    Operation.
	 * @param array<int, string> $known    Known personal values to mask.
	 * @param bool               $deferred Sampled by the caller; closing it holds it until send_deferred().
	 */
	public function start_transaction( string $name, string $op, array $known, bool $deferred = false ): void {
		if ( null !== $this->transaction ) {
			$this->finish_transaction( 'ok' );
		}

		$this->trace_known = array_values( $known );
		$redactor          = $this->redactor->with_known_values( $known );
		$context           = TransactionContext::make()->setName( $redactor->text( $name ) );
		$context->setOp( $redactor->text( $op ) );
		if ( $deferred ) {
			// The plugin already decided to sample it; traces_sample_rate must not decide again.
			$context->setSampled( true );
		}
		$this->transaction          = $this->hub->startTransaction( $context );
		$this->transaction_deferred = $deferred;
		$this->hub->setSpan( $this->transaction );
	}

	/**
	 * Flushes buffered logs, then closes the open transaction (sent when sampled).
	 *
	 * @param string $status Span status.
	 */
	public function finish_transaction( string $status ): void {
		$this->close_transaction( self::span_status( $status ) );
	}

	/**
	 * Closes the open transaction with the SDK status of an HTTP response code.
	 *
	 * @param int $code HTTP response code.
	 */
	public function finish_transaction_for_http_status( int $code ): void {
		$this->close_transaction( SpanStatus::createFromHttpStatusCode( $code ) );
	}

	/**
	 * Flushes buffered logs, then closes the transaction with $status.
	 *
	 * @param SpanStatus $status Transaction status.
	 */
	private function close_transaction( SpanStatus $status ): void {
		if ( null !== $this->transaction && $this->transaction_deferred ) {
			$this->hold_transaction( $this->transaction, $status );

			return;
		}

		// Logs first, while the transaction is still on the scope: their envelope header then
		// carries the transaction's trace ID, matching the trace ID of each log item.
		$this->flush();

		$transaction = $this->transaction;
		if ( null !== $transaction ) {
			$transaction->setStatus( $status );
			try {
				// Still on the scope while finishing, so the envelope keeps the transaction's own
				// dynamic sampling context (and trace ID) rather than the scope's fallback.
				$this->with_redactor( array(), static fn(): ?\Sentry\EventId => $transaction->finish() );
			} finally {
				$this->transaction = null;
				$this->hub->setSpan( null );
			}
		}

		$this->trace_known = array();
	}

	/**
	 * Closes a deferred transaction: it ends now but is only sent by send_deferred().
	 *
	 * @param Transaction $transaction Open deferred transaction.
	 * @param SpanStatus  $status      Transaction status.
	 */
	private function hold_transaction( Transaction $transaction, SpanStatus $status ): void {
		$transaction->setStatus( $status );
		try {
			$this->deferred->hold( $transaction, microtime( true ), $this->trace_known );
		} finally {
			$this->transaction          = null;
			$this->transaction_deferred = false;
			$this->trace_known          = array();
			$this->hub->setSpan( null );
		}
	}

	/**
	 * Runs $callback inside a child span of the open transaction; without one, $callback just runs.
	 *
	 * @param string             $op             Span operation.
	 * @param string             $description    Span description.
	 * @param callable           $callback       Code to measure; called exactly once.
	 * @param callable           $data_of_result Maps the result of $callback to span data.
	 * @param array<int, string> $known          Known personal values to mask in description and data.
	 * @return mixed Result of $callback.
	 * @throws \Throwable The exception of $callback, unchanged.
	 */
	public function span( string $op, string $description, callable $callback, callable $data_of_result, array $known ): mixed {
		$parent = $this->hub->getSpan();
		if ( null === $this->transaction || null === $parent ) {
			return $callback();
		}

		// Masked now: the transaction is sent later, possibly after the order context is gone.
		$this->remember( $known );
		$redactor = $this->redactor->with_known_values( $known );
		$context  = SpanContext::make()->setOp( $redactor->text( $op ) )->setDescription( $redactor->text( $description ) );
		$span     = $parent->startChild( $context );
		$this->hub->setSpan( $span );

		try {
			$result = $callback();
			$data   = self::span_data( $redactor, $data_of_result, $result );
			$span->setStatus( self::http_span_status( $data ) );
			$span->setData( $data );

			return $result;
		} catch ( \Throwable $failure ) {
			$span->setStatus( SpanStatus::internalError() );
			throw $failure;
		} finally {
			$span->finish();
			$this->hub->setSpan( $parent );
		}
	}

	/**
	 * Buffers a structured log, masked now so the order context still applies.
	 *
	 * @param string               $level Log level.
	 * @param string               $msg   Log body.
	 * @param array<string, mixed> $attrs Log attributes.
	 * @param array<int, string>   $known Known personal values to mask.
	 * @throws InvalidArgumentException For an unknown level.
	 */
	public function log( string $level, string $msg, array $attrs, array $known ): void {
		if ( ! isset( self::LOG_LEVELS[ $level ] ) ) {
			throw new InvalidArgumentException( 'Unknown log level.' );
		}

		$this->remember( $known );
		$this->log_known = self::union( $this->log_known, $known );
		$redactor        = $this->redactor->with_known_values( $known );
		$log             = new Log( microtime( true ), $this->trace_id(), LogLevel::{self::LOG_LEVELS[ $level ]}(), $redactor->text( $msg ) );
		$log->setAttribute( 'sentry.release', $this->config->release );
		$log->setAttribute( 'sentry.environment', $this->config->environment );
		$log->setAttribute( 'site', $this->config->site );
		foreach ( LogAttributes::normalize( $attrs, $redactor ) as $key => $value ) {
			$log->setAttribute( $key, $value );
		}

		$this->logs[] = $log;
		if ( count( $this->logs ) > self::MAX_BUFFERED_LOGS ) {
			array_shift( $this->logs );
		}
	}

	/**
	 * Buffers a trace metric, masked now so the order context still applies.
	 *
	 * @param string               $type  `counter` or `distribution`.
	 * @param string               $name  Metric name.
	 * @param float                $value Value.
	 * @param string               $unit  SDK unit name; empty for none.
	 * @param array<string, mixed> $attrs Attributes.
	 * @param array<int, string>   $known Known personal values to mask.
	 * @throws InvalidArgumentException For an unknown type or unit.
	 */
	public function metric( string $type, string $name, float $value, string $unit, array $attrs, array $known ): void {
		if ( '' !== $unit && ! method_exists( Unit::class, $unit ) ) {
			throw new InvalidArgumentException( 'Unknown metric unit.' );
		}

		$this->remember( $known );
		$this->metric_known = self::union( $this->metric_known, $known );
		$redactor           = $this->redactor->with_known_values( $known );
		$trace_id           = new TraceId( $this->trace_id() );
		$span_id            = $this->span_id();
		$attributes         = array(
			'sentry.release'     => $this->config->release,
			'sentry.environment' => $this->config->environment,
			'site'               => $this->config->site,
		) + MetricAttributes::normalize( $attrs, $redactor );
		$sdk_unit           = '' === $unit ? null : Unit::{$unit}();
		$metric             = match ( $type ) {
			'counter'      => new CounterMetric( $name, $value, $trace_id, $span_id, $attributes, microtime( true ), $sdk_unit ),
			'distribution' => new DistributionMetric( $name, $value, $trace_id, $span_id, $attributes, microtime( true ), $sdk_unit ),
			default        => throw new InvalidArgumentException( 'Unknown metric type.' ),
		};

		$this->metrics->add( $metric, null !== $this->transaction && $this->transaction_deferred );
	}

	/**
	 * Merges data into the trace context of the open transaction.
	 *
	 * @param array<string, int|float|string|bool> $data Trace data.
	 */
	public function set_transaction_data( array $data ): void {
		$this->transaction?->setData( $data );
	}

	/**
	 * Drops deferred transactions and the metrics recorded inside them.
	 */
	public function discard_deferred(): void {
		$this->deferred->clear();
		$this->metrics->drop_deferred();
	}

	/**
	 * Sends deferred metrics, then each deferred transaction with the end time it closed at.
	 *
	 * @throws \Throwable The first redaction failure; the other items are still sent.
	 */
	public function send_deferred(): void {
		$first = null;
		try {
			$this->send_metrics( true );
		} catch ( \Throwable $failure ) {
			$first = $failure;
		}

		foreach ( $this->deferred->take() as $held ) {
			try {
				$this->send_held( $held['tx'], $held['end'], $held['known'] );
			} catch ( \Throwable $failure ) {
				$first ??= $failure;
			}
		}

		if ( null !== $first ) {
			throw $first;
		}
	}

	/**
	 * Starts the time budget of the shutdown flush; wired in a later task.
	 *
	 * @param float $seconds Budget in seconds.
	 */
	public function begin_send_budget( float $seconds ): void {}

	/**
	 * Sends one held transaction while it is the hub's current span, so its envelope keeps its own
	 * trace header, masked with the known values it collected.
	 *
	 * @param Transaction        $transaction Held transaction.
	 * @param float              $end         Time it closed at.
	 * @param array<int, string> $known       Known personal values of its trace.
	 */
	private function send_held( Transaction $transaction, float $end, array $known ): void {
		$this->hub->setSpan( $transaction );
		try {
			$this->with_redactor( $known, static fn(): ?\Sentry\EventId => $transaction->finish( $end ) );
		} finally {
			$this->hub->setSpan( null );
		}
	}

	/**
	 * Sends a cron monitor check-in.
	 *
	 * @param string               $slug     Monitor slug.
	 * @param string               $status   `in_progress`, `ok` or `error`.
	 * @param string|null          $id       Check-in ID of the matching `in_progress` check-in.
	 * @param float|null           $duration Run time in seconds.
	 * @param array<string, mixed> $schedule Monitor configuration, see Backend::check_in().
	 * @throws InvalidArgumentException For an unknown status.
	 */
	public function check_in( string $slug, string $status, ?string $id, ?float $duration, array $schedule ): ?string {
		if ( ! isset( self::CHECK_IN_STATUSES[ $status ] ) ) {
			throw new InvalidArgumentException( 'Unknown check-in status.' );
		}

		$check_in_status = CheckInStatus::{self::CHECK_IN_STATUSES[ $status ]}();
		$monitor_config  = self::monitor_config( $schedule );

		return $this->with_redactor( array(), fn(): ?string => $this->hub->captureCheckIn( $slug, $check_in_status, $duration, $monitor_config, $id ) );
	}

	/**
	 * Records a breadcrumb masked now with the known values of the call.
	 *
	 * @param string               $category Category.
	 * @param string               $message  Message.
	 * @param array<string, mixed> $data     Metadata.
	 * @param string               $level    Breadcrumb level.
	 * @param array<int, string>   $known    Known personal values to mask.
	 */
	public function add_breadcrumb( string $category, string $message, array $data, string $level, array $known ): void {
		$redactor   = $this->redactor->with_known_values( $known );
		$masked     = LogAttributes::normalize( $data, $redactor );
		$breadcrumb = new Breadcrumb( $level, Breadcrumb::TYPE_DEFAULT, $category, $redactor->text( $message ), $masked );
		// Through with_redactor() so a before_breadcrumb failure is rethrown to Monitor, not swallowed.
		$this->with_redactor( $known, fn(): bool => $this->hub->addBreadcrumb( $breadcrumb ) );
	}

	/**
	 * Drops every recorded breadcrumb.
	 */
	public function clear_breadcrumbs(): void {
		$this->hub->configureScope( static fn( Scope $scope ): Scope => $scope->clearBreadcrumbs() );
	}

	/**
	 * Whether logs, metrics or deferred transactions are waiting to be sent.
	 */
	public function has_pending(): bool {
		return array() !== $this->logs || ! $this->metrics->is_empty() || ! $this->deferred->is_empty();
	}

	/**
	 * Sends buffered logs, then the metrics that do not belong to a deferred transaction.
	 */
	public function flush(): void {
		$this->send_logs();
		$this->send_metrics( false );
	}

	/**
	 * Sends buffered logs through the plugin hub.
	 */
	private function send_logs(): void {
		if ( array() === $this->logs ) {
			return;
		}

		$logs            = $this->logs;
		$known           = $this->log_known;
		$this->logs      = array();
		$this->log_known = array();
		$this->with_redactor( $known, fn(): ?\Sentry\EventId => $this->hub->captureEvent( Event::createLogs()->setLogs( $logs ) ) );
	}

	/**
	 * Sends the buffered metrics of one kind as one `trace_metric` envelope.
	 *
	 * @param bool $deferred Whether to send the metrics of deferred transactions.
	 */
	private function send_metrics( bool $deferred ): void {
		$metrics = $this->metrics->take( $deferred );
		$known   = $this->metric_known;
		if ( $this->metrics->is_empty() ) {
			$this->metric_known = array();
		}
		if ( array() === $metrics ) {
			return;
		}

		$this->with_redactor( $known, fn(): ?\Sentry\EventId => $this->hub->captureEvent( Event::createMetrics()->setMetrics( $metrics ) ) );
	}

	/**
	 * Client options: no integrations, no PII, the WordPress HTTP client and redaction callbacks.
	 *
	 * @param SentryDsn           $dsn  DSN.
	 * @param HttpClientInterface $http HTTP client.
	 * @return array<string, mixed>
	 */
	private function options( SentryDsn $dsn, HttpClientInterface $http ): array {
		return array(
			'dsn'                     => $dsn->value(),
			'environment'             => $this->config->environment,
			'release'                 => $this->config->release,
			'default_integrations'    => false,
			'integrations'            => array(),
			'send_default_pii'        => false,
			'spotlight'               => false,
			'server_name'             => '',
			'enable_logs'             => true,
			'traces_sample_rate'      => $this->config->traces_sample_rate,
			'http_client'             => $http,
			'before_send'             => fn( Event $event ): ?Event => $this->scrub_event( $event ),
			'before_send_transaction' => fn( Event $event ): ?Event => $this->scrub_event( $event ),
			'before_send_check_in'    => fn( Event $event ): ?Event => $this->scrub_event( $event ),
			'before_send_log'         => fn( Log $log ): ?Log => $this->scrub_log( $log ),
			'before_breadcrumb'       => fn( Breadcrumb $breadcrumb ): ?Breadcrumb => $this->scrub_breadcrumb( $breadcrumb ),
			'max_breadcrumbs'         => 50,
		);
	}

	/**
	 * Captures one issue with call-specific tags, fingerprint and known values.
	 *
	 * @param array<string, mixed>                $tags        Event tags.
	 * @param array<int, string>                  $fingerprint Grouping fingerprint.
	 * @param array<int, string>                  $known       Known personal values.
	 * @param array<string, array<string, mixed>> $contexts Context blocks by name.
	 * @param callable(): ?\Sentry\EventId        $send        Capture call on the hub.
	 * @param Severity|null                       $level       Event severity; the SDK default when null.
	 */
	private function capture( array $tags, array $fingerprint, array $known, array $contexts, callable $send, ?Severity $level = null ): ?string {
		$event_id = $this->with_redactor(
			$known,
			fn(): ?\Sentry\EventId => $this->hub->withScope(
				static function ( Scope $scope ) use ( $tags, $fingerprint, $contexts, $send, $level ): ?\Sentry\EventId {
					if ( null !== $level ) {
						$scope->setLevel( $level );
					}
					$scope->setTags( array_map( 'strval', array_filter( $tags, 'is_scalar' ) ) );
					foreach ( $contexts as $name => $context ) {
						$scope->setContext( (string) $name, $context );
					}
					if ( array() !== $fingerprint ) {
						$scope->setFingerprint( array_values( $fingerprint ) );
					}

					return $send();
				}
			)
		);

		return null === $event_id ? null : (string) $event_id;
	}

	/**
	 * Runs a capture with the known values applied by the before_send* callbacks; a redaction
	 * failure inside a callback dropped the payload and is rethrown here.
	 *
	 * @template T
	 * @param array<int, string> $known Known personal values.
	 * @param callable(): T      $send  Capture call.
	 * @return T
	 * @throws \Throwable The redaction failure.
	 */
	private function with_redactor( array $known, callable $send ): mixed {
		$this->remember( $known );
		$this->active        = $this->redactor->with_known_values( self::union( $known, $this->trace_known ) );
		$this->scrub_failure = null;
		try {
			$result = $send();
		} finally {
			$this->active = $this->redactor;
		}

		$failure = $this->take_scrub_failure();
		if ( null !== $failure ) {
			throw $failure;
		}

		return $result;
	}

	/**
	 * Returns and clears the failure recorded by a before_send* callback.
	 */
	private function take_scrub_failure(): ?\Throwable {
		$failure             = $this->scrub_failure;
		$this->scrub_failure = null;

		return $failure;
	}

	/**
	 * Callback for before_send*: removes host, request and user data and masks every string.
	 *
	 * @param Event $event Event about to be sent.
	 */
	private function scrub_event( Event $event ): ?Event {
		try {
			$event->setServerName( null );
			$event->setRequest( array() );
			$event->setUser( null );
			$event->setOsContext( null );
			$event->setTags( array_map( 'strval', $this->active->tags( $event->getTags() ) ) );
			$event->setExtra( (array) $this->active->value( $event->getExtra() ) );
			$this->scrub_message( $event );
			$this->scrub_exceptions( $event );
			$this->scrub_breadcrumbs( $event );
			$this->scrub_spans( $event );
			$this->scrub_trace_metadata( $event );

			return $event;
		} catch ( \Throwable $failure ) {
			$this->scrub_failure = $failure;

			return null;
		}
	}

	/**
	 * Masks the message and its parameters.
	 *
	 * @param Event $event Event.
	 */
	private function scrub_message( Event $event ): void {
		$message = $event->getMessage();
		if ( null === $message ) {
			return;
		}

		$formatted = $event->getMessageFormatted();
		$event->setMessage(
			$this->active->text( $message ),
			array_map( fn( string $param ): string => $this->active->text( $param ), $event->getMessageParams() ),
			null === $formatted ? null : $this->active->text( $formatted )
		);
	}

	/**
	 * Masks exception values and drops frame variables (function arguments) everywhere.
	 *
	 * @param Event $event Event.
	 */
	private function scrub_exceptions( Event $event ): void {
		foreach ( $event->getExceptions() as $exception ) {
			$exception->setValue( $this->active->text( $exception->getValue() ) );
			self::drop_frame_vars( $exception->getStacktrace() );
		}
		self::drop_frame_vars( $event->getStacktrace() );
	}

	/**
	 * Masks the breadcrumbs of an event again with the event's own known values.
	 *
	 * @param Event $event Event.
	 */
	private function scrub_breadcrumbs( Event $event ): void {
		$event->setBreadcrumb( array_map( fn( Breadcrumb $breadcrumb ): Breadcrumb => $this->mask_breadcrumb( $breadcrumb ), $event->getBreadcrumbs() ) );
	}

	/**
	 * Masks span descriptions and data of a transaction.
	 *
	 * @param Event $event Transaction event.
	 */
	private function scrub_spans( Event $event ): void {
		foreach ( $event->getSpans() as $span ) {
			$description = $span->getDescription();
			if ( null !== $description ) {
				$span->setDescription( $this->active->text( $description ) );
			}
			$op = $span->getOp();
			if ( null !== $op ) {
				$span->setOp( $this->active->text( $op ) );
			}
			// setData() merges, so every key is overwritten with its masked value.
			$span->setData( LogAttributes::normalize( $span->getData(), $this->active ) );
		}
	}

	/**
	 * Masks the transaction name, every context (including `trace` with its op, description and
	 * data) and the dynamic sampling context that becomes the envelope `trace` header.
	 *
	 * @param Event $event Event.
	 */
	private function scrub_trace_metadata( Event $event ): void {
		$transaction = $event->getTransaction();
		if ( null !== $transaction ) {
			$event->setTransaction( $this->active->text( $transaction ) );
		}

		foreach ( $event->getContexts() as $name => $context ) {
			$masked = 'trace' === $name
				? $this->trace_redaction->trace_context( $context, $this->active )
				: (array) $this->active->value( $context );
			$event->setContext( $name, $masked );
		}

		$this->scrub_dsc( $event );
	}

	/**
	 * Masks the free-text entries of the dynamic sampling context (envelope `trace` header).
	 *
	 * @param Event $event Event.
	 */
	private function scrub_dsc( Event $event ): void {
		$dsc = $event->getSdkMetadata( 'dynamic_sampling_context' );
		if ( ! $dsc instanceof DynamicSamplingContext ) {
			return;
		}

		foreach ( $dsc->getEntries() as $key => $value ) {
			// The DSC is frozen once built; overwriting is the only way to mask it.
			$dsc->set( $key, $this->trace_redaction->dsc_entry( $key, $value, $this->active ), true );
		}
	}

	/**
	 * Scope processor for log envelopes: masks their trace header; a failure drops the envelope.
	 *
	 * @param Event $event Logs event.
	 */
	private function scrub_logs_event( Event $event ): ?Event {
		try {
			$this->scrub_dsc( $event );

			return $event;
		} catch ( \Throwable $failure ) {
			$this->scrub_failure = $failure;

			return null;
		}
	}

	/**
	 * Adds known values to the open transaction's set.
	 *
	 * @param array<int, string> $known Known personal values.
	 */
	private function remember( array $known ): void {
		if ( null !== $this->transaction ) {
			$this->trace_known = self::union( $this->trace_known, $known );
		}
	}

	/**
	 * Union of two value lists.
	 *
	 * @param array<int, string> $a First list.
	 * @param array<int, string> $b Second list.
	 * @return list<string>
	 */
	private static function union( array $a, array $b ): array {
		return array_values( array_unique( array_merge( $a, $b ) ) );
	}

	/**
	 * Callback for before_send_log; logs are already masked in log(), this guards any other path.
	 *
	 * @param Log $log Log about to be sent.
	 */
	private function scrub_log( Log $log ): ?Log {
		try {
			return $log->setBody( $this->active->text( $log->getBody() ) );
		} catch ( \Throwable $failure ) {
			$this->scrub_failure = $failure;

			return null;
		}
	}

	/**
	 * Callback for before_breadcrumb: masks the message and metadata.
	 *
	 * @param Breadcrumb $breadcrumb Breadcrumb about to be recorded.
	 */
	private function scrub_breadcrumb( Breadcrumb $breadcrumb ): ?Breadcrumb {
		try {
			return $this->mask_breadcrumb( $breadcrumb );
		} catch ( \Throwable $failure ) {
			$this->scrub_failure = $failure;

			return null;
		}
	}

	/**
	 * Masks the message and metadata of a breadcrumb with the active redactor.
	 *
	 * @param Breadcrumb $breadcrumb Breadcrumb.
	 */
	private function mask_breadcrumb( Breadcrumb $breadcrumb ): Breadcrumb {
		$message = $breadcrumb->getMessage();
		$masked  = null === $message ? $breadcrumb : $breadcrumb->withMessage( $this->active->text( $message ) );
		foreach ( $breadcrumb->getMetadata() as $name => $value ) {
			$masked = $masked->withMetadata( (string) $name, $this->active->value( $value ) );
		}

		return $masked;
	}

	/**
	 * Trace ID of the current span, or of the plugin scope's propagation context.
	 */
	private function trace_id(): string {
		$span = $this->hub->getSpan();
		if ( null !== $span ) {
			return (string) $span->getTraceId();
		}

		$trace_id = '';
		$this->hub->configureScope(
			static function ( Scope $scope ) use ( &$trace_id ): void {
				$trace_id = (string) $scope->getPropagationContext()->getTraceId();
			}
		);

		return $trace_id;
	}

	/**
	 * Span ID of the current span, or of the plugin scope's propagation context.
	 */
	private function span_id(): SpanId {
		$span = $this->hub->getSpan();
		if ( null !== $span ) {
			return $span->getSpanId();
		}

		$span_id = null;
		$this->hub->configureScope(
			static function ( Scope $scope ) use ( &$span_id ): void {
				$span_id = $scope->getPropagationContext()->getSpanId();
			}
		);

		return $span_id ?? new SpanId( '0000000000000000' );
	}

	/**
	 * Masked span data of a finished call. A failing mapper only loses the data: the failure is
	 * reported by class name and the caller's result is kept.
	 *
	 * @param Redactor $redactor       Redactor with the call's known values.
	 * @param callable $data_of_result Maps the result to span data.
	 * @param mixed    $result         Result of the measured call.
	 * @return array<string, mixed>
	 */
	private static function span_data( Redactor $redactor, callable $data_of_result, mixed $result ): array {
		try {
			$data = $data_of_result( $result );
			return is_array( $data ) ? LogAttributes::normalize( $data, $redactor ) : array();
		} catch ( \Throwable $failure ) {
			InternalFailure::report( $failure );

			return array();
		}
	}

	/**
	 * Span status of a call that returned normally: an HTTP response code maps to its SDK status,
	 * a transport failure (`error.type`, no response code) is `deadline_exceeded` for a timeout and
	 * `internal_error` otherwise, anything else is `ok`.
	 *
	 * @param array<string, mixed> $data Masked span data.
	 */
	private static function http_span_status( array $data ): SpanStatus {
		$code = $data['http.response.status_code'] ?? null;

		if ( is_int( $code ) ) {
			return SpanStatus::createFromHttpStatusCode( $code );
		}
		if ( ! isset( $data['error.type'] ) ) {
			return SpanStatus::ok();
		}

		return TransportErrorData::TIMEOUT === $data['error.type'] ? SpanStatus::deadlineExceeded() : SpanStatus::internalError();
	}

	/**
	 * Removes the recorded function arguments of every frame.
	 *
	 * @param Stacktrace|null $stacktrace Stack trace.
	 */
	private static function drop_frame_vars( ?Stacktrace $stacktrace ): void {
		foreach ( null === $stacktrace ? array() : $stacktrace->getFrames() as $frame ) {
			$frame->setVars( array() );
		}
	}

	/**
	 * SDK span status for a Monitor status string.
	 *
	 * @param string $status Status, for example `ok`.
	 */
	private static function span_status( string $status ): SpanStatus {
		return SpanStatus::{self::SPAN_STATUSES[ $status ] ?? 'unknownError'}();
	}

	/**
	 * Monitor configuration from the schedule array of Backend::check_in().
	 *
	 * @param array<string, mixed> $schedule Schedule settings.
	 * @throws InvalidArgumentException For an unknown unit.
	 */
	private static function monitor_config( array $schedule ): MonitorConfig {
		$unit = (string) ( $schedule['unit'] ?? '' );
		if ( ! in_array( $unit, self::SCHEDULE_UNITS, true ) ) {
			throw new InvalidArgumentException( 'Unknown monitor schedule unit.' );
		}

		return new MonitorConfig(
			MonitorSchedule::interval( (int) ( $schedule['interval'] ?? 0 ), MonitorScheduleUnit::{$unit}() ),
			(int) ( $schedule['checkin_margin'] ?? 0 ),
			(int) ( $schedule['max_runtime'] ?? 0 ),
			(string) ( $schedule['timezone'] ?? 'UTC' ),
			(int) ( $schedule['failure_issue_threshold'] ?? 1 ),
			(int) ( $schedule['recovery_threshold'] ?? 1 )
		);
	}
}
