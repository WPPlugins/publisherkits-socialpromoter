<?php
/**
 * PK Core source authority: deterministic classification of a URL's domain.
 *
 * Added in core 0.9.26 with PKCORE_Fetcher (core proposal 4 Nov 2026, owner
 * option C). Single-sourced from DiaryDesk's PKDIARY_Authority, with the UK
 * statistics bodies StatsDesk needs. A domain list, not a model.
 *
 * @package PublisherKits\Core
 * @since   0.9.26
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Authority' ) ) {

	/**
	 * Classes: statutory / government / regulator / intergovernmental / charity /
	 * professional_body / organiser / secondary / commercial_pr / aggregator /
	 * unknown.
	 *
	 * "Primary" classes are the ones whose page can confirm a fact (a date in
	 * DiaryDesk, a figure in StatsDesk). An aggregator never confirms anything,
	 * and a secondary source (a House of Commons Library briefing) never
	 * verifies an official figure.
	 */
	class PKCORE_Authority {

		const PRIMARY = array( 'statutory', 'government', 'regulator', 'intergovernmental', 'charity', 'professional_body', 'organiser' );

		/**
		 * Suffix => class. Longest match wins.
		 *
		 * @return array<string,string>
		 */
		public static function domains() {
			$d = array(
				'legislation.gov.uk'                          => 'statutory',
				'eur-lex.europa.eu'                           => 'statutory',
				'gov.uk'                                      => 'government',
				'gov.scot'                                    => 'government',
				'gov.wales'                                   => 'government',
				'llyw.cymru'                                  => 'government',
				'nidirect.gov.uk'                             => 'government',
				'parliament.uk'                               => 'government',
				'nhs.uk'                                      => 'government',
				'gov'                                         => 'government',
				'gov.ie'                                      => 'government',
				// UK statistics producers (StatsDesk brief 5.1, Appendix A).
				'ons.gov.uk'                                  => 'government',
				'nomisweb.co.uk'                              => 'government',
				'england.nhs.uk'                              => 'government',
				'explore-education-statistics.service.gov.uk' => 'government',
				'nisra.gov.uk'                                => 'government',
				'nrscotland.gov.uk'                           => 'government',
				'bankofengland.co.uk'                         => 'government',
				'hse.gov.uk'                                  => 'regulator',
				'acas.org.uk'                                 => 'regulator',
				'ico.org.uk'                                  => 'regulator',
				'fca.org.uk'                                  => 'regulator',
				'equalityhumanrights.com'                     => 'regulator',
				'cqc.org.uk'                                  => 'regulator',
				'lowpay.gov.uk'                               => 'regulator',
				'un.org'                                      => 'intergovernmental',
				'who.int'                                     => 'intergovernmental',
				'ilo.org'                                     => 'intergovernmental',
				'oecd.org'                                    => 'intergovernmental',
				'europa.eu'                                   => 'intergovernmental',
				'unesco.org'                                  => 'intergovernmental',
				'cipd.org'                                    => 'professional_body',
				'cipp.org.uk'                                 => 'professional_body',
				'rec.uk.com'                                  => 'professional_body',
				'ise.org.uk'                                  => 'professional_body',
				'lawsociety.org.uk'                           => 'professional_body',
				'icaew.com'                                   => 'professional_body',
				// A briefing ABOUT official figures is not their source.
				'commonslibrary.parliament.uk'                => 'secondary',
				'researchbriefings.files.parliament.uk'       => 'secondary',
				'awarenessdays.com'                           => 'aggregator',
				'daysoftheyear.com'                           => 'aggregator',
				'nationaltoday.com'                           => 'aggregator',
				'timeanddate.com'                             => 'aggregator',
				'officeholidays.com'                          => 'aggregator',
				'calendarific.com'                            => 'aggregator',
				'date.nager.at'                               => 'aggregator',
				'wikipedia.org'                               => 'aggregator',
				'diarydays.co.uk'                             => 'aggregator',
				'publicholidays.co.uk'                        => 'aggregator',
				'fred.stlouisfed.org'                         => 'aggregator',
				'tradingeconomics.com'                        => 'aggregator',
				'statista.com'                                => 'aggregator',
				'macrotrends.net'                             => 'aggregator',
				'countryeconomy.com'                          => 'aggregator',
			);
			/**
			 * Filters the domain => class map. Add a domain; do not demote an
			 * aggregator to a primary class to make a check pass.
			 *
			 * @since 0.9.26
			 * @param array<string,string> $d Suffix => class.
			 */
			return function_exists( 'apply_filters' ) ? (array) apply_filters( 'pkcore_authority_domains', $d ) : $d;
		}

		/**
		 * Host of a URL, lower-cased, without "www." or a trailing dot.
		 *
		 * @param string $url URL.
		 * @return string
		 */
		public static function host( $url ) {
			$h = strtolower( (string) parse_url( (string) $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure, no WP needed.
			return preg_replace( '/^www\./', '', rtrim( $h, '.' ) );
		}

		/**
		 * Class a URL.
		 *
		 * @param string $url           URL.
		 * @param string $organiser_url The organiser's own site: a match is 'organiser'.
		 * @param bool   $registered    The organiser has a verified charity/registration number.
		 * @return string
		 */
		public static function classify( $url, $organiser_url = '', $registered = false ) {
			$host = self::host( $url );
			if ( '' === $host ) {
				return 'unknown';
			}
			$best = '';
			$cls  = 'unknown';
			foreach ( self::domains() as $suffix => $c ) {
				$suffix = strtolower( (string) $suffix );
				if ( ( $host === $suffix || substr( $host, -strlen( '.' . $suffix ) ) === '.' . $suffix ) && strlen( $suffix ) > strlen( $best ) ) {
					$best = $suffix;
					$cls  = (string) $c;
				}
			}
			if ( 'unknown' === $cls && $organiser_url && self::host( $organiser_url ) === $host ) {
				$cls = $registered ? 'charity' : 'organiser';
			}
			return $cls;
		}

		/**
		 * Can a page of this class confirm a fact?
		 *
		 * @param string $source_class Class.
		 * @return bool
		 */
		public static function is_primary( $source_class ) {
			return in_array( $source_class, self::PRIMARY, true );
		}

		/**
		 * Can this URL confirm a fact? Shorthand for is_primary( classify() ).
		 *
		 * @param string $url           URL.
		 * @param string $organiser_url Organiser site.
		 * @return bool
		 */
		public static function can_confirm( $url, $organiser_url = '' ) {
			return self::is_primary( self::classify( $url, $organiser_url ) );
		}

		/**
		 * Authority score 0..1 for relevance scoring.
		 *
		 * @param string $source_class Class.
		 * @return float
		 */
		public static function weight( $source_class ) {
			$w = array(
				'statutory'         => 1.0,
				'government'        => 0.95,
				'regulator'         => 0.9,
				'intergovernmental' => 0.85,
				'charity'           => 0.75,
				'professional_body' => 0.75,
				'organiser'         => 0.6,
				'secondary'         => 0.4,
				'commercial_pr'     => 0.2,
				'aggregator'        => 0.25,
				'unknown'           => 0.3,
			);
			return isset( $w[ $source_class ] ) ? $w[ $source_class ] : 0.3;
		}
	}
}
