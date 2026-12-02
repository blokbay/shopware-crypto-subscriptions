<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Service;

/**
 * Renewal calendar of a crypto subscription: pure functions, no platform calls, so that they can be unit tested on their own.
 *
 * Model: the customer pays one period in advance. "next" is the end of the period already paid (the due date of the next payment).
 * Some days before "next" a renewal order is created and the payment link is emailed; reminders follow after the due date; after the
 * grace period an unpaid subscription is suspended and, after more days, it expires. Nothing is ever charged automatically.
 *
 * Same calendar as the Blokbay Crypto Subscriptions plugin for WooCommerce (ported, no platform calls).
 */

/**
 * Dates and decisions of the renewal cycle. All times are Unix timestamps (UTC).
 */
final class Schedule {
	const DAY     = 86400;
	const PERIODS = array( 'week', 'month', 'year' );

	/**
	 * Statuses whose subscription still needs the hourly check.
	 */
	const LIVE = array( 'active', 'suspended', 'pending-cancel' );

	/**
	 * Default renewal settings.
	 */
	const DEFAULTS = array(
		'invoice_days'  => 3,
		'reminder_days' => array( 0, 3 ),
		'grace_days'    => 7,
		'expire_days'   => 14,
	);

	/**
	 * Valid billing period ("month" when unknown).
	 *
	 * @param mixed $period Period.
	 * @return string
	 */
	public static function period( $period ) {
		return in_array( $period, self::PERIODS, true ) ? $period : 'month';
	}

	/**
	 * Day of the month (1-31) of a timestamp, in UTC.
	 *
	 * @param int $ts Timestamp.
	 * @return int
	 */
	public static function day_of( $ts ) {
		return (int) gmdate( 'j', (int) $ts );
	}

	/**
	 * Adds one billing period. Months and years keep the day of the month of the start ($anchor), moved to the last day when the
	 * month is shorter (31 January -> 28/29 February -> 31 March), and keep the time of day.
	 *
	 * @param int    $ts     Start of the period.
	 * @param string $period week, month or year.
	 * @param int    $anchor Day of the month to keep (0 = day of $ts).
	 * @return int
	 */
	public static function add_period( $ts, $period, $anchor = 0 ) {
		$ts     = (int) $ts;
		$period = self::period( $period );
		if ( 'week' === $period ) {
			return $ts + 7 * self::DAY;
		}
		$anchor = ( $anchor >= 1 && $anchor <= 31 ) ? (int) $anchor : self::day_of( $ts );
		$y      = (int) gmdate( 'Y', $ts );
		$m      = (int) gmdate( 'n', $ts );
		if ( 'year' === $period ) {
			++$y;
		} else {
			++$m;
			if ( $m > 12 ) {
				$m = 1;
				++$y;
			}
		}
		$dim = (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) );
		$d   = min( $anchor, $dim );
		return gmmktime( (int) gmdate( 'G', $ts ), (int) gmdate( 'i', $ts ), (int) gmdate( 's', $ts ), $m, $d, $y );
	}

	/**
	 * Cleans the renewal settings (non-negative whole days, reminders sorted and within the grace period).
	 *
	 * @param array $cfg Raw settings.
	 * @return array
	 */
	public static function config( array $cfg ) {
		$out = self::DEFAULTS;
		foreach ( array( 'invoice_days', 'grace_days', 'expire_days' ) as $k ) {
			if ( isset( $cfg[ $k ] ) && is_numeric( $cfg[ $k ] ) ) {
				$out[ $k ] = max( 0, min( 365, (int) $cfg[ $k ] ) );
			}
		}
		if ( isset( $cfg['reminder_days'] ) ) {
			$out['reminder_days'] = self::days_list( $cfg['reminder_days'], $out['grace_days'] );
		}
		return $out;
	}

	/**
	 * List of reminder days from "0, 3, 5" (or an array): unique, sorted, between 0 and the grace period (a reminder after the
	 * suspension would never be sent, the suspension email takes its place).
	 *
	 * @param mixed $value Comma separated days or array.
	 * @param int   $max   Last day allowed.
	 * @return int[]
	 */
	public static function days_list( $value, $max ) {
		$items = is_array( $value ) ? $value : explode( ',', (string) $value );
		$days  = array();
		foreach ( $items as $v ) {
			$v = trim( (string) $v );
			if ( '' !== $v && ctype_digit( $v ) && (int) $v < (int) $max ) {
				$days[ (int) $v ] = (int) $v;
			}
		}
		sort( $days );
		return $days;
	}

	/**
	 * Start of a new subscription paid at $paid_at: the first period is paid, the next payment is due one period later.
	 *
	 * @param int    $paid_at Time of the first payment.
	 * @param string $period  Billing period.
	 * @return array next, anchor, payments.
	 */
	public static function start( $paid_at, $period ) {
		$anchor = self::day_of( $paid_at );
		return array(
			'next'     => self::add_period( $paid_at, $period, $anchor ),
			'anchor'   => $anchor,
			'payments' => 1,
		);
	}

	/**
	 * Dates after a renewal payment. Paid while active (before the end of the grace period): the new period starts at the old due
	 * date, so the calendar never drifts. Paid while suspended: the new period starts at the payment, because the customer had no
	 * access in the meantime.
	 *
	 * @param array $sub     Subscription (status, next, anchor, period, payments).
	 * @param int   $paid_at Time of the payment.
	 * @return array next, anchor, payments.
	 */
	public static function after_payment( array $sub, $paid_at ) {
		$period = self::period( isset( $sub['period'] ) ? $sub['period'] : '' );
		if ( isset( $sub['status'] ) && 'suspended' === $sub['status'] ) {
			$base   = max( (int) $paid_at, (int) $sub['next'] );
			$anchor = self::day_of( $base );
		} else {
			$base   = (int) $sub['next'];
			$anchor = ! empty( $sub['anchor'] ) ? (int) $sub['anchor'] : self::day_of( $base );
		}
		return array(
			'next'     => self::add_period( $base, $period, $anchor ),
			'anchor'   => $anchor,
			'payments' => (int) ( isset( $sub['payments'] ) ? $sub['payments'] : 0 ) + 1,
		);
	}

	/**
	 * True when a subscription with a fixed number of payments has received all of them.
	 *
	 * @param array $sub Subscription.
	 * @return bool
	 */
	public static function all_paid( array $sub ) {
		$length = isset( $sub['length'] ) ? (int) $sub['length'] : 0;
		return $length > 0 && (int) ( isset( $sub['payments'] ) ? $sub['payments'] : 0 ) >= $length;
	}

	/**
	 * What the hourly check must do now for one subscription.
	 *
	 * Fields used: status, next, renewal (open renewal order id, 0 when none), reminders (offsets already sent), suspended (time of
	 * the suspension), payments, length.
	 *
	 * @param array $sub Subscription.
	 * @param int   $now Current time.
	 * @param array $cfg Renewal settings (config()).
	 * @return array action (none, invoice, remind, suspend, expire, end, cancel) and, for remind, the offsets to mark as sent.
	 */
	public static function decide( array $sub, $now, array $cfg ) {
		$cfg    = self::config( $cfg );
		$status = isset( $sub['status'] ) ? (string) $sub['status'] : '';
		$next   = (int) ( isset( $sub['next'] ) ? $sub['next'] : 0 );
		$now    = (int) $now;
		$none   = array( 'action' => 'none' );
		if ( 'pending-cancel' === $status ) {
			return $now >= $next ? array( 'action' => 'cancel' ) : $none;
		}
		if ( 'suspended' === $status ) {
			$since = (int) ( isset( $sub['suspended'] ) ? $sub['suspended'] : 0 );
			return $now >= $since + $cfg['expire_days'] * self::DAY ? array( 'action' => 'expire' ) : $none;
		}
		if ( 'active' !== $status || $next <= 0 ) {
			return $none;
		}
		if ( self::all_paid( $sub ) ) {
			return $now >= $next ? array( 'action' => 'end' ) : $none;
		}
		if ( empty( $sub['renewal'] ) ) {
			return $now >= $next - $cfg['invoice_days'] * self::DAY ? array( 'action' => 'invoice' ) : $none;
		}
		if ( $now >= $next + $cfg['grace_days'] * self::DAY ) {
			return array( 'action' => 'suspend' );
		}
		$sent = array_map( 'intval', isset( $sub['reminders'] ) && is_array( $sub['reminders'] ) ? $sub['reminders'] : array() );
		$due  = array();
		foreach ( $cfg['reminder_days'] as $d ) {
			if ( $now >= $next + $d * self::DAY && ! in_array( $d, $sent, true ) ) {
				$due[] = $d;
			}
		}
		// After a pause of the cron several reminders may be due: one email only, and all of them are marked as sent.
		return $due ? array(
			'action' => 'remind',
			'mark'   => $due,
		) : $none;
	}

	/**
	 * Status after the customer (or the store) cancels. While the paid period is running the subscription stays usable until its
	 * end ("pending-cancel"); after the due date, or when it is suspended, it is cancelled at once.
	 *
	 * @param array $sub Subscription.
	 * @param int   $now Current time.
	 * @return string New status, or an empty string when the subscription cannot be cancelled.
	 */
	public static function status_after_cancel( array $sub, $now ) {
		$status = isset( $sub['status'] ) ? (string) $sub['status'] : '';
		if ( 'suspended' === $status || 'pending' === $status ) {
			return 'cancelled';
		}
		if ( 'active' !== $status ) {
			return '';
		}
		return (int) $now < (int) ( isset( $sub['next'] ) ? $sub['next'] : 0 ) ? 'pending-cancel' : 'cancelled';
	}

	/**
	 * Last day on which the open renewal can be paid before the suspension (due date + grace period).
	 *
	 * @param array $sub Subscription.
	 * @param array $cfg Renewal settings.
	 * @return int
	 */
	public static function pay_by( array $sub, array $cfg ) {
		$cfg = self::config( $cfg );
		return (int) $sub['next'] + $cfg['grace_days'] * self::DAY;
	}

	/**
	 * Date on which a suspended subscription expires.
	 *
	 * @param array $sub Subscription.
	 * @param array $cfg Renewal settings.
	 * @return int
	 */
	public static function expires_at( array $sub, array $cfg ) {
		$cfg = self::config( $cfg );
		return (int) ( isset( $sub['suspended'] ) ? $sub['suspended'] : 0 ) + $cfg['expire_days'] * self::DAY;
	}
}
