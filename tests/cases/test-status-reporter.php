<?php
/**
 * The status reporter: what a change to a CiteCue post in WordPress turns into
 * on its way to CiteCue.
 *
 * The invariants that matter: nothing runs in the editor's request, a change is
 * never lost to a report that was already in flight, a failing CiteCue is
 * retried on a bounded schedule and never wedges the site, and the plugin sends
 * nothing at all until the site is connected.
 *
 * Time and WP-Cron are faked: the reporter takes an injectable clock and cron
 * spawner, so no test waits for anything.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Status_Reporter
 */
class Test_Citecue_Status_Reporter extends Citecue_Test_Case {

	const T0 = 1800000000;

	/**
	 * Reporter under test (the plugin's own, with its hooks attached).
	 *
	 * @var Citecue_Status_Reporter
	 */
	private $reporter;

	/**
	 * The fake clock.
	 *
	 * @var int
	 */
	private $now;

	/**
	 * How many times the cron spawner was called.
	 *
	 * @var int
	 */
	private $spawns;

	/**
	 * Connects the site on an https address and fakes time and cron.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );
		$this->set_permalink_structure( '/%postname%/' );

		$this->plugin->settings->update(
			array(
				'api_key'        => self::API_KEY,
				'public_key'     => self::PUBLIC_KEY,
				'ingest_enabled' => true,
			)
		);

		$this->now      = self::T0;
		$this->spawns   = 0;
		$this->reporter = $this->plugin->reporter;
		$this->reporter->set_clock(
			function () {
				return $this->now;
			}
		);
		$this->reporter->set_spawner(
			function () {
				++$this->spawns;
			}
		);
	}

	/**
	 * Puts the singleton reporter back to real time and real cron.
	 *
	 * @return void
	 */
	public function tear_down() {
		$this->reporter->set_clock( null );
		$this->reporter->set_spawner( null );
		parent::tear_down();
	}

	/**
	 * A post CiteCue pushed.
	 *
	 * @param array  $args   wp_insert_post() overrides.
	 * @param string $suffix Distinguishes the external id.
	 * @return int
	 */
	private function make_post( array $args = array(), $suffix = '1' ) {
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_status'  => 'draft',
					'post_title'   => 'Acme ' . $suffix,
					'post_content' => '<p>Original ' . $suffix . '</p>',
				),
				$args
			)
		);
		update_post_meta( $id, '_citecue_external_id', 'optp_' . $suffix );
		update_post_meta( $id, '_citecue_source', 'citecue_autofix:optp_' . $suffix );
		update_post_meta( $id, '_citecue_content_hash', md5( get_post( $id )->post_content ) );
		return $id;
	}

	/**
	 * Queues a 2xx reply.
	 *
	 * @param string $result Result word.
	 * @param array  $extra  More reply fields.
	 * @return void
	 */
	private function reply_ok( $result = 'mirrored', array $extra = array() ) {
		$this->http->queue(
			'content_status',
			200,
			wp_json_encode(
				array_merge(
					array(
						'ok'     => true,
						'result' => $result,
					),
					$extra
				)
			)
		);
	}

	/**
	 * The body of the nth request sent.
	 *
	 * @param int $index Request index.
	 * @return array
	 */
	private function sent( $index = 0 ) {
		$requests = $this->http->requests( 'content_status' );
		return json_decode( $requests[ $index ]['args']['body'], true );
	}

	/**
	 * Whether a post has a pending mark.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private function is_pending( $id ) {
		wp_cache_delete( $id, 'post_meta' );
		return '' !== (string) get_post_meta( $id, Citecue_Status_Reporter::META_PENDING, true );
	}

	/**
	 * Marks a post and moves the clock on a second, so marks sort.
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	private function mark_and_tick( $id ) {
		$this->reporter->mark( $id );
		++$this->now;
	}

	/**
	 * Advances the fake clock by a given amount on every request, so a test can
	 * spend the run's time budget without waiting.
	 *
	 * @param int $seconds Seconds each request takes.
	 * @return void
	 */
	private function each_request_takes( $seconds ) {
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( $seconds ) {
				$this->now += $seconds;
				return $pre;
			},
			5
		);
	}

	/**
	 * Runs fn when a request goes out, i.e. while a report is in flight.
	 *
	 * @param callable $callback Callback.
	 * @return void
	 */
	private function during_the_request( $callback ) {
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( $callback ) {
				call_user_func( $callback );
				return $pre;
			},
			5
		);
	}

	// ---------------------------------------------------------------------
	// Hooks: what marks a post.
	// ---------------------------------------------------------------------

	/**
	 * @return void
	 */
	public function test_publishing_a_citecue_post_marks_it_and_schedules_the_drain() {
		$id = $this->make_post();
		$this->assertFalse( $this->is_pending( $id ) );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);

		$this->assertTrue( $this->is_pending( $id ) );
		$this->assertSame( self::T0, (int) get_post_meta( $id, Citecue_Status_Reporter::META_PENDING, true ) );
		$this->assertSame( self::T0, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_trashing_restoring_and_other_status_changes_mark_the_post() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );

		wp_trash_post( $id );
		$this->assertTrue( $this->is_pending( $id ) );
	}

	/**
	 * @return void
	 */
	public function test_a_post_without_both_metas_is_ignored() {
		$only_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $only_id, '_citecue_external_id', 'optp_x' );
		$plain = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		foreach ( array( $only_id, $plain ) as $id ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'publish',
				)
			);
			$this->assertFalse( $this->is_pending( $id ) );
		}
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * Revisions, attachments and other children never report.
	 *
	 * @return void
	 */
	public function test_other_post_types_are_ignored() {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			)
		);
		update_post_meta( $id, '_citecue_external_id', 'optp_a' );
		update_post_meta( $id, '_citecue_source', 'citecue_autofix:optp_a' );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'private',
			)
		);
		$this->assertFalse( $this->is_pending( $id ) );
	}

	/**
	 * Saving without changing status, text or address is not a change.
	 *
	 * @return void
	 */
	public function test_a_save_that_changes_nothing_marks_nothing() {
		$id = $this->make_post();
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'A new title',
			)
		);
		$this->assertFalse( $this->is_pending( $id ) );
	}

	/**
	 * @return void
	 */
	public function test_nothing_is_marked_while_suspended_around_the_plugins_own_push() {
		$id = $this->make_post();

		$this->reporter->suspend();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->reporter->resume();
		$this->assertFalse( $this->is_pending( $id ) );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		$this->assertTrue( $this->is_pending( $id ) );
	}

	/**
	 * @return void
	 */
	public function test_nothing_is_marked_when_the_site_is_not_connected() {
		$this->plugin->settings->update(
			array(
				'api_key'       => '',
				'api_key_clear' => 1,
			)
		);
		$id = $this->make_post();

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);

		$this->assertFalse( $this->is_pending( $id ) );
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_nothing_is_marked_when_content_pushes_are_not_accepted() {
		$this->plugin->settings->update( array( 'ingest_enabled' => false ) );
		$id = $this->make_post();

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);

		$this->assertFalse( $this->is_pending( $id ) );
	}

	/**
	 * CiteCue would answer 400 to an http address, and the plugin refuses
	 * pushes there too, so nothing is marked or sent.
	 *
	 * @return void
	 */
	public function test_nothing_is_marked_or_sent_on_a_plain_http_site() {
		$id = $this->make_post();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->assertTrue( $this->is_pending( $id ) );

		update_option( 'home', 'http://example.org' );

		$other = $this->make_post( array(), '2' );
		wp_update_post(
			array(
				'ID'          => $other,
				'post_status' => 'publish',
			)
		);
		$this->assertFalse( $this->is_pending( $other ) );

		$this->reporter->drain();
		$this->assertSame( 0, $this->http->count( 'content_status' ) );
	}

	/**
	 * @return void
	 */
	public function test_marking_keeps_an_existing_marks_time_and_resets_the_retry_state() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		update_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, 3 );
		update_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, self::T0 + 1000 );
		update_post_meta( $id, Citecue_Status_Reporter::META_CAUGHT_UP, 1 );
		$generation = (int) get_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, true );

		$this->now += 500;
		$this->reporter->mark( $id );

		$this->assertSame( self::T0, (int) get_post_meta( $id, Citecue_Status_Reporter::META_PENDING, true ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, true ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_CAUGHT_UP, true ) );
		$this->assertSame( $generation + 1, (int) get_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, true ) );
	}

	/**
	 * @return void
	 */
	public function test_marking_schedules_the_drain_now_and_spawns_cron() {
		$id = $this->make_post();

		$this->reporter->mark( $id );

		$this->assertSame( self::T0, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
		$this->assertSame( 1, $this->spawns );
	}

	/**
	 * WordPress ignores a second single event for a hook within ten minutes of
	 * an existing one, so a later-scheduled drain has to be moved, not added to.
	 *
	 * @return void
	 */
	public function test_marking_pulls_a_later_drain_forward() {
		wp_schedule_single_event( self::T0 + 1800, Citecue_Status_Reporter::DRAIN_HOOK );
		$id = $this->make_post();

		$this->reporter->mark( $id );

		$this->assertSame( self::T0, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
		$this->assertCount(
			1,
			array_filter(
				(array) _get_cron_array(),
				static function ( $events ) {
					return isset( $events[ Citecue_Status_Reporter::DRAIN_HOOK ] );
				}
			)
		);
		$this->assertSame( 1, $this->spawns );
	}

	/**
	 * @return void
	 */
	public function test_the_sequence_is_allocated_atomically_and_counts_up_from_zero() {
		$id = $this->make_post();

		$this->assertSame( 0, $this->reporter->current_seq( $id ), 'A post pushed before 1.5.0 starts at 0.' );
		$this->assertSame( 1, $this->reporter->build( $id )['seq'] );
		$this->assertSame( 2, $this->reporter->build( $id )['seq'] );
		$this->assertSame( 2, $this->reporter->current_seq( $id ) );
	}

	/**
	 * Runs a competing write to a meta row just before each of the reporter's own
	 * UPDATEs of it, as a concurrent request would.
	 *
	 * @param string $key   Meta key.
	 * @param int    $times How many UPDATEs to beat (0 for all of them).
	 * @param int    $only_post Only beat UPDATEs of this post's row (0 for any).
	 * @return void
	 */
	private function race_the_update( $key, $times = 0, $only_post = 0 ) {
		global $wpdb;
		$beaten = 0;
		$busy   = false;
		add_filter(
			'query',
			function ( $sql ) use ( $key, $times, $only_post, &$beaten, &$busy ) {
				global $wpdb;
				if ( $busy || 0 !== strpos( $sql, "UPDATE {$wpdb->postmeta} SET meta_value" ) || ! preg_match( '/WHERE meta_id = (\d+) /', $sql, $m ) ) {
					return $sql;
				}
				$busy = true;
				$hit  = $wpdb->get_row( $wpdb->prepare( "SELECT meta_key, post_id FROM {$wpdb->postmeta} WHERE meta_id = %d", (int) $m[1] ), ARRAY_A );
				$busy = false;
				if ( ! $hit || $hit['meta_key'] !== $key || ( $only_post && (int) $hit['post_id'] !== $only_post ) ) {
					return $sql;
				}
				if ( $times > 0 && $beaten >= $times ) {
					return $sql;
				}
				++$beaten;
				$busy = true;
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 10 WHERE meta_id = %d", (int) $m[1] ) );
				$busy = false;
				return $sql;
			}
		);
	}

	/**
	 * A competing request that wins the race forces a re-read, never a repeat.
	 *
	 * @return void
	 */
	public function test_a_sequence_beaten_to_the_update_is_re_read_and_retried() {
		$id = $this->make_post();
		$this->assertSame( 1, $this->reporter->build( $id )['seq'] );
		$this->race_the_update( Citecue_Status_Reporter::META_SEQ, 1 );

		$seq = $this->reporter->build( $id )['seq'];

		$this->assertSame( 12, $seq, 'Read 1, beaten to 11, re-read, took 12.' );
		$this->assertSame( 12, $this->reporter->current_seq( $id ) );
	}

	/**
	 * A sequence that can't be allocated sends nothing and keeps the mark.
	 *
	 * @return void
	 */
	public function test_a_sequence_that_cannot_be_allocated_sends_nothing_and_keeps_the_mark() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->race_the_update( Citecue_Status_Reporter::META_SEQ );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 0, $this->http->count( 'content_status' ) );
		$this->assertTrue( $this->is_pending( $id ) );
		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_a_generation_that_cannot_be_allocated_still_changes() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$before = (int) get_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, true );
		$this->race_the_update( Citecue_Status_Reporter::META_GENERATION );

		$this->reporter->mark( $id );

		wp_cache_delete( $id, 'post_meta' );
		$this->assertNotSame( $before, (int) get_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, true ) );
	}

	// ---------------------------------------------------------------------
	// Review round: replies, outages, stuck entries, fences.
	// ---------------------------------------------------------------------

	/**
	 * @return array<string,array{0:int,1:string}>
	 */
	public function provide_unusable_success_bodies() {
		return array(
			'html from a WAF'   => array( 200, '<html><body>Just a moment...</body></html>' ),
			'empty body'        => array( 204, '' ),
			'ok is false'       => array( 200, '{"ok":false,"result":"mirrored"}' ),
			'no result'         => array( 200, '{"ok":true}' ),
			'an unknown result' => array( 200, '{"ok":true,"result":"banana"}' ),
		);
	}

	/**
	 * A 2xx that is not CiteCue's reply is a failure to retry, not "applied".
	 *
	 * @dataProvider provide_unusable_success_bodies
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Body.
	 * @return void
	 */
	public function test_a_success_that_is_not_a_citecue_reply_is_retried( $status, $body ) {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->mark( $id );
		$this->http->queue( 'content_status', $status, $body );

		$this->reporter->drain();

		$this->assertTrue( $this->is_pending( $id ), 'The mark is kept.' );
		$this->assertSame( 1, (int) get_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_PERMALINK, true ), 'Nothing is recorded as reported.' );
	}

	/**
	 * @return void
	 */
	public function test_an_outage_reply_holds_back_the_whole_site_not_just_its_post() {
		$first  = $this->make_post( array(), '1' );
		$second = $this->make_post( array(), '2' );
		$this->mark_and_tick( $first );
		$this->mark_and_tick( $second );
		$this->http->queue( 'content_status', 503, '{"error":"disabled"}', array( 'Retry-After' => '600' ) );

		$until = $this->now + 600;

		$this->reporter->drain();
		$this->assertSame( 1, $this->http->count( 'content_status' ) );
		$this->assertSame( $until, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );

		$this->now += 100;
		$this->reporter->drain();

		$this->assertSame( 1, $this->http->count( 'content_status' ), 'The second post is not tried into the same outage.' );
		$this->assertSame( $until, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_a_mark_on_a_post_that_is_gone_is_purged_and_schedules_nothing() {
		update_post_meta( 999999, Citecue_Status_Reporter::META_PENDING, self::T0 );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );

		$this->reporter->drain();

		$this->assertSame( 0, $this->http->count( 'content_status' ) );
		$this->assertSame( '', (string) get_post_meta( 999999, Citecue_Status_Reporter::META_PENDING, true ) );
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_a_mark_on_a_post_that_is_no_longer_tracked_is_purged() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		delete_post_meta( $id, '_citecue_source' );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );

		$this->reporter->drain();

		$this->assertFalse( $this->is_pending( $id ) );
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_a_delete_option_that_is_not_a_report_is_purged_and_schedules_nothing() {
		add_option( 'citecue_deleted_report_77', 'garbage', '', 'no' );
		add_option( 'citecue_deleted_report_78', array( 'pending' => self::T0 ), '', 'no' );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );

		$this->reporter->drain();

		$this->assertFalse( get_option( 'citecue_deleted_report_77' ) );
		$this->assertFalse( get_option( 'citecue_deleted_report_78' ) );
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * A stored report missing its bookkeeping keys is still sent, without notices.
	 *
	 * @return void
	 */
	public function test_a_delete_option_without_bookkeeping_keys_is_still_sent() {
		$id = $this->make_post();
		wp_delete_post( $id, true );
		$name   = 'citecue_deleted_report_' . $id;
		$stored = get_option( $name );
		update_option( $name, array( 'report' => $stored['report'] ), false );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 1, $this->http->count( 'content_status' ) );
		$this->assertFalse( get_option( $name ) );
	}

	/**
	 * @return void
	 */
	public function test_catching_up_never_lowers_a_counter_that_moved_on() {
		$id = $this->make_post();
		$this->reporter->build( $id );
		$this->race_the_update( Citecue_Status_Reporter::META_SEQ, 1 );

		$catch_up = new ReflectionMethod( $this->reporter, 'catch_up' );
		$catch_up->setAccessible( true );
		$catch_up->invoke(
			$this->reporter,
			array(
				'kind' => 'post',
				'id'   => $id,
				'gen'  => 0,
			),
			5
		);

		$this->assertSame( 11, $this->reporter->current_seq( $id ), 'Beaten to 11, re-read, 11 is already past 5.' );
	}

	/**
	 * @return void
	 */
	public function test_a_report_for_an_entry_that_changed_meanwhile_does_not_record_what_it_sent() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->mark( $id );
		$this->during_the_request(
			function () use ( $id ) {
				$this->reporter->mark( $id );
			}
		);
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_PERMALINK, true ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_EDITED, true ) );
	}

	/**
	 * A change landing between the generation check and the delete is re-marked.
	 *
	 * @return void
	 */
	public function test_a_change_between_the_check_and_the_clear_is_not_lost() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$fired = false;
		add_action(
			'delete_post_meta',
			function ( $meta_ids, $post_id, $key ) use ( $id, &$fired ) {
				if ( ! $fired && (int) $post_id === $id && Citecue_Status_Reporter::META_PENDING === $key ) {
					$fired = true;
					// A concurrent request's mark, landing just before our delete.
					update_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, 9 );
				}
			},
			10,
			3
		);
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertTrue( $fired );
		$this->assertTrue( $this->is_pending( $id ), 'The newer change is re-marked.' );
		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * A mark that read the pending meta just before a finishing drain cleared
	 * it must still leave its change queued: the drain's second generation
	 * check has already passed by the time the mark bumps the generation.
	 *
	 * @return void
	 */
	public function test_a_mark_racing_a_finishing_drain_is_not_lost() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		wp_cache_delete( $id, 'post_meta' );
		$captured_gen = (int) get_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, true );

		$finish = new ReflectionMethod( Citecue_Status_Reporter::class, 'finish_entry' );
		$finish->setAccessible( true );
		$reporter = $this->reporter;
		$fired    = false;
		$filter   = function ( $value, $object_id, $key, $single ) use ( $id, $captured_gen, $finish, $reporter, &$fired, &$filter ) {
			if ( $fired || (int) $object_id !== $id || Citecue_Status_Reporter::META_PENDING !== $key ) {
				return $value;
			}
			$fired = true;
			remove_filter( 'get_post_metadata', $filter, 10 );
			// The mark reads the pending meta...
			wp_cache_delete( $id, 'post_meta' );
			$read = get_post_meta( $id, $key, $single );
			// ...then a drain whose report was captured before this change
			// finishes, before the mark carries on.
			$finish->invoke(
				$reporter,
				array(
					'kind' => 'post',
					'id'   => $id,
					'gen'  => $captured_gen,
				)
			);
			return $single ? array( $read ) : $read;
		};
		add_filter( 'get_post_metadata', $filter, 10, 4 );

		$this->reporter->mark( $id );

		$this->assertTrue( $fired );
		$this->assertTrue( $this->is_pending( $id ), 'The newer change is still queued.' );
	}

	/**
	 * @return void
	 */
	public function test_a_run_leaves_room_for_the_last_request_inside_the_budget() {
		$ids = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$ids[ $i ] = $this->make_post( array(), (string) $i );
			$this->mark_and_tick( $ids[ $i ] );
		}
		$this->each_request_takes( 13 );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 2, $this->http->count( 'content_status' ), '26 s in, a 5 s request could end past 30 s: not started.' );
	}

	/**
	 * One entry that can't get a sequence is backed off and the run goes on.
	 *
	 * @return void
	 */
	public function test_an_entry_without_a_sequence_is_backed_off_and_the_run_goes_on() {
		$stuck = $this->make_post( array(), 'stuck' );
		$fine  = $this->make_post( array(), 'fine' );
		$this->mark_and_tick( $stuck );
		$this->mark_and_tick( $fine );
		$this->race_the_update( Citecue_Status_Reporter::META_SEQ, 0, $stuck );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 1, $this->http->count( 'content_status' ) );
		$this->assertSame( 'optp_fine', $this->sent()['external_id'] );
		$this->assertTrue( $this->is_pending( $stuck ) );
		$this->assertFalse( $this->is_pending( $fine ) );
		$this->assertSame( 1, (int) get_post_meta( $stuck, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
		$this->assertGreaterThan( $this->now, (int) get_post_meta( $stuck, Citecue_Status_Reporter::META_NOT_BEFORE, true ) );
	}

	/**
	 * A permanent delete has no second chance, so it is stored even when no
	 * sequence could be allocated, above the post's counter.
	 *
	 * @return void
	 */
	public function test_a_delete_is_stored_even_when_no_sequence_can_be_allocated() {
		$id = $this->make_post();
		$this->reporter->build( $id );
		$this->reporter->build( $id );
		$this->race_the_update( Citecue_Status_Reporter::META_SEQ, 0, $id );

		wp_delete_post( $id, true );

		$stored = get_option( 'citecue_deleted_report_' . $id );
		$this->assertIsArray( $stored );
		$this->assertSame( 'deleted', $stored['report']['status'] );
		$this->assertGreaterThan( 2, $stored['report']['seq'] );
	}

	/**
	 * A duplicate meta row can't make the swap match twice.
	 *
	 * @return void
	 */
	public function test_a_duplicate_counter_row_does_not_break_the_allocation() {
		$id = $this->make_post();
		$this->assertSame( 1, $this->reporter->build( $id )['seq'] );
		add_post_meta( $id, Citecue_Status_Reporter::META_SEQ, 1 );

		$this->assertSame( 2, $this->reporter->build( $id )['seq'] );
		$this->assertSame( 3, $this->reporter->build( $id )['seq'] );
	}

	/**
	 * The given-up record fades after thirty days.
	 *
	 * @return void
	 */
	public function test_the_given_up_record_expires_after_thirty_days() {
		update_option(
			Citecue_Status_Reporter::GIVEN_UP_OPTION,
			array(
				'count' => 2,
				'last'  => time() - 31 * DAY_IN_SECONDS,
			),
			false
		);
		$this->assertSame( 0, Citecue_Status_Reporter::given_up()['count'] );

		update_option(
			Citecue_Status_Reporter::GIVEN_UP_OPTION,
			array(
				'count' => 2,
				'last'  => time() - 5 * DAY_IN_SECONDS,
			),
			false
		);
		$this->assertSame( 2, Citecue_Status_Reporter::given_up()['count'] );
	}

	// ---------------------------------------------------------------------
	// The report itself.
	// ---------------------------------------------------------------------

	/**
	 * @dataProvider provide_status_normalization
	 *
	 * @param string $wordpress WordPress status.
	 * @param string $reported  What CiteCue is told.
	 * @return void
	 */
	public function test_statuses_are_normalized( $wordpress, $reported ) {
		register_post_status( 'editorial_review', array( 'public' => false ) );

		$this->assertSame( $reported, Citecue_Status_Reporter::normalize_status( $wordpress ) );
	}

	/**
	 * WordPress status to reported status.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public function provide_status_normalization() {
		return array(
			'publish'             => array( 'publish', 'publish' ),
			'draft'               => array( 'draft', 'draft' ),
			'pending'             => array( 'pending', 'draft' ),
			'private'             => array( 'private', 'draft' ),
			'scheduled'           => array( 'future', 'draft' ),
			'trash'               => array( 'trash', 'trash' ),
			'custom editorial'    => array( 'editorial_review', 'draft' ),
			'unregistered status' => array( 'whatever', 'draft' ),
		);
	}

	/**
	 * @return void
	 */
	public function test_a_published_report_carries_the_address_and_the_edited_flag() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );

		$report = $this->reporter->build( $id );

		$this->assertSame(
			array( 'external_id', 'source', 'site_url', 'post_id', 'status', 'permalink', 'edited', 'seq', 'observed_at' ),
			array_keys( $report )
		);
		$this->assertSame( 'optp_1', $report['external_id'] );
		$this->assertSame( 'citecue_autofix:optp_1', $report['source'] );
		$this->assertSame( 'https://example.org/', $report['site_url'] );
		$this->assertSame( $id, $report['post_id'] );
		$this->assertSame( 'publish', $report['status'] );
		$this->assertSame( get_permalink( $id ), $report['permalink'] );
		$this->assertFalse( $report['edited'] );
		$this->assertSame( self::T0, $report['observed_at'] );
	}

	/**
	 * @return void
	 */
	public function test_only_a_published_report_carries_a_permalink() {
		$id = $this->make_post( array( 'post_status' => 'private' ) );

		$report = $this->reporter->build( $id );

		$this->assertSame( 'draft', $report['status'] );
		$this->assertArrayNotHasKey( 'permalink', $report );
	}

	/**
	 * The same hash test as the content endpoint's edited_locally().
	 *
	 * @return void
	 */
	public function test_edited_follows_the_content_hash() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->suspend();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Changed by a person</p>',
			)
		);
		$this->reporter->resume();

		$this->assertTrue( $this->reporter->build( $id )['edited'] );

		delete_post_meta( $id, '_citecue_content_hash' );
		$this->assertFalse( $this->reporter->build( $id )['edited'], 'No stored hash means never pushed by this plugin: not edited.' );
	}

	// ---------------------------------------------------------------------
	// Permanent deletes.
	// ---------------------------------------------------------------------

	/**
	 * @return void
	 */
	public function test_a_permanent_delete_stores_its_own_option_and_the_drain_sends_it() {
		global $wpdb;
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->after_push( $id );

		wp_delete_post( $id, true );

		$name = 'citecue_deleted_report_' . $id;
		$this->assertIsArray( get_option( $name ) );
		$this->assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ), array( 'no', 'off' ), 'Not autoloaded.' );
		$this->assertSame( self::T0, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );

		$this->reply_ok();
		$this->reporter->drain();

		$body = $this->sent();
		$this->assertSame( 'deleted', $body['status'] );
		$this->assertSame( $id, $body['post_id'] );
		$this->assertSame( 'optp_1', $body['external_id'] );
		$this->assertArrayNotHasKey( 'edited', $body );
		$this->assertArrayNotHasKey( 'permalink', $body );
		$this->assertSame( 1, $body['seq'] );
		$this->assertFalse( get_option( $name ), 'A sent delete report is removed.' );
	}

	/**
	 * @return void
	 */
	public function test_a_delete_of_a_post_that_is_not_a_citecue_post_stores_nothing() {
		global $wpdb;
		$id = self::factory()->post->create();

		wp_delete_post( $id, true );

		$this->assertSame( '0', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'citecue\\_deleted\\_report\\_%'" ) );
	}

	/**
	 * @return void
	 */
	public function test_a_failed_delete_report_backs_off_and_is_sent_again() {
		$id = $this->make_post();
		wp_delete_post( $id, true );
		$name = 'citecue_deleted_report_' . $id;

		$this->http->queue( 'content_status', 500, '{}' );
		$this->reply_ok();
		$this->reporter->drain();
		$stored = get_option( $name );
		$this->assertSame( 1, $stored['attempts'] );
		$this->assertGreaterThanOrEqual( self::T0 + 60, $stored['not_before'] );

		$this->reporter->drain();
		$this->assertSame( 1, $this->http->count( 'content_status' ), 'Not due yet.' );

		$this->now = $stored['not_before'];
		$this->reporter->drain();
		$this->assertSame( 2, $this->http->count( 'content_status' ) );
		$this->assertFalse( get_option( $name ) );
	}

	// ---------------------------------------------------------------------
	// The drain.
	// ---------------------------------------------------------------------

	/**
	 * The default query leaves trashed posts out; the queue must not.
	 *
	 * @return void
	 */
	public function test_the_drain_finds_trashed_posts() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		wp_trash_post( $id );
		$this->assertSame( 'trash', get_post_status( $id ) );

		$this->reply_ok();
		$this->reporter->drain();

		$this->assertSame( 1, $this->http->count( 'content_status' ) );
		$this->assertSame( 'trash', $this->sent()['status'] );
		$this->assertFalse( $this->is_pending( $id ) );
	}

	/**
	 * @return void
	 */
	public function test_the_request_is_authenticated_and_does_not_follow_redirects() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->reply_ok();

		$this->reporter->drain();

		$request = $this->http->last( 'content_status' );
		$this->assertSame( 'https://app.citecue.com/api/delivery/v2/content-status', $request['url'] );
		$this->assertSame( 'Bearer ' . self::API_KEY, $request['args']['headers']['Authorization'] );
		$this->assertSame( 'wordpress', $request['args']['headers']['X-Citecue-Channel'] ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the channel name on the wire.
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertSame( 5, $request['args']['timeout'] );
		$this->assertSame( 'POST', $request['args']['method'] );
	}

	/**
	 * What is sent is the post as it is when the run happens, not as it was when
	 * it was marked.
	 *
	 * @return void
	 */
	public function test_a_report_is_built_at_send_time() {
		$id = $this->make_post();
		$this->reporter->mark( $id );

		$this->reporter->suspend();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->reporter->resume();

		$this->reply_ok();
		$this->reporter->drain();

		$this->assertSame( 'publish', $this->sent()['status'] );
		$this->assertSame( get_permalink( $id ), $this->sent()['permalink'] );
	}

	/**
	 * Writes what a CiteCue push in another PHP process leaves behind: the rows
	 * change, this process's cached copies don't.
	 *
	 * @param int $id       Post ID.
	 * @param int $category Category to move the post to, or 0 to leave it.
	 * @return int The counter the push returned to CiteCue as its baseline.
	 */
	private function push_from_another_process( $id, $category = 0 ) {
		global $wpdb;

		$content = '<p>Pushed again</p>';
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'  => 'publish',
				'post_name'    => 'pushed-again',
				'post_content' => $content,
			),
			array( 'ID' => $id )
		);
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => md5( $content ) ),
			array(
				'post_id'  => $id,
				'meta_key' => '_citecue_content_hash',
			)
		);
		if ( $category ) {
			$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => $id ) );
			$wpdb->insert(
				$wpdb->term_relationships,
				array(
					'object_id'        => $id,
					'term_taxonomy_id' => get_term( $category )->term_taxonomy_id,
				)
			);
		}
		$wpdb->delete(
			$wpdb->postmeta,
			array(
				'post_id'  => $id,
				'meta_key' => Citecue_Status_Reporter::META_PENDING,
			)
		);

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $id, Citecue_Status_Reporter::META_SEQ ) );
	}

	/**
	 * A run loads its posts up front. One that CiteCue pushes while an earlier
	 * report is in flight gets a number above the push's baseline, so CiteCue
	 * would believe an old copy.
	 *
	 * @return void
	 */
	public function test_a_post_pushed_during_the_run_is_reported_as_pushed() {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$old    = self::factory()->category->create( array( 'slug' => 'old-category' ) );
		$new    = self::factory()->category->create( array( 'slug' => 'new-category' ) );
		$first  = $this->make_post( array(), '1' );
		$second = $this->make_post( array( 'post_category' => array( $old ) ), '2' );
		$this->mark_and_tick( $first );
		$this->mark_and_tick( $second );
		get_the_category( $second );

		$baseline = null;
		$this->during_the_request(
			function () use ( $second, $new, &$baseline ) {
				if ( null === $baseline ) {
					$baseline = $this->push_from_another_process( $second, $new );
				}
			}
		);
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 2, $this->http->count( 'content_status' ) );
		$report = $this->sent( 1 );
		$this->assertGreaterThan( $baseline, $report['seq'], 'CiteCue will apply this report.' );
		$this->assertSame( 'publish', $report['status'] );
		$this->assertSame( 'https://example.org/new-category/pushed-again/', $report['permalink'] );
		$this->assertFalse( $report['edited'] );
	}

	/**
	 * The number is taken before the post is read: a push that lands just
	 * before it is in the report, and one that lands after it returns a baseline
	 * the report doesn't beat.
	 *
	 * @return void
	 */
	public function test_a_push_just_before_the_number_is_taken_is_in_the_report() {
		$id       = $this->make_post();
		$baseline = null;
		$filter   = function ( $sql ) use ( $id, &$baseline ) {
			if ( null === $baseline && 0 === strpos( $sql, 'SELECT meta_id, meta_value' ) && false !== strpos( $sql, "'" . Citecue_Status_Reporter::META_SEQ . "'" ) ) {
				$baseline = 0;
				$baseline = $this->push_from_another_process( $id );
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$report = $this->reporter->build( $id );
		remove_filter( 'query', $filter );

		$this->assertNotNull( $baseline, 'The push landed.' );
		$this->assertGreaterThan( $baseline, $report['seq'] );
		$this->assertSame( 'publish', $report['status'] );
		$this->assertFalse( $report['edited'] );
	}

	/**
	 * @return void
	 */
	public function test_a_run_sends_at_most_twenty_oldest_first_and_reschedules_for_the_rest() {
		$ids = array();
		for ( $i = 1; $i <= 22; $i++ ) {
			$ids[ $i ] = $this->make_post( array(), (string) $i );
			$this->mark_and_tick( $ids[ $i ] );
		}
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 20, $this->http->count( 'content_status' ) );
		$this->assertSame( 'optp_1', $this->sent( 0 )['external_id'] );
		$this->assertSame( 'optp_20', $this->sent( 19 )['external_id'] );
		$this->assertFalse( $this->is_pending( $ids[1] ) );
		$this->assertTrue( $this->is_pending( $ids[21] ) );
		$this->assertTrue( $this->is_pending( $ids[22] ) );
		$this->assertSame( $this->now + 60, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );

		$this->now += 60;
		$this->reporter->drain();
		$this->assertSame( 22, $this->http->count( 'content_status' ) );
		$this->assertFalse( $this->is_pending( $ids[22] ) );
	}

	/**
	 * @return void
	 */
	public function test_a_run_skips_posts_that_are_not_due_yet_without_counting_them() {
		$waiting = $this->make_post( array(), 'waiting' );
		$this->mark_and_tick( $waiting );
		update_post_meta( $waiting, Citecue_Status_Reporter::META_NOT_BEFORE, $this->now + 500 );
		$due = $this->make_post( array(), 'due' );
		$this->mark_and_tick( $due );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 1, $this->http->count( 'content_status' ) );
		$this->assertSame( 'optp_due', $this->sent()['external_id'] );
		$this->assertTrue( $this->is_pending( $waiting ) );
		$this->assertSame( (int) get_post_meta( $waiting, Citecue_Status_Reporter::META_NOT_BEFORE, true ), wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_a_run_stops_after_thirty_seconds() {
		$ids = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$ids[ $i ] = $this->make_post( array(), (string) $i );
			$this->mark_and_tick( $ids[ $i ] );
		}
		$this->each_request_takes( 20 );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 2, $this->http->count( 'content_status' ), '20 s and 40 s in: the third report is not started.' );
		$this->assertTrue( $this->is_pending( $ids[3] ) );
		$this->assertTrue( $this->is_pending( $ids[4] ) );
		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @dataProvider provide_run_stopping_failures
	 *
	 * @param int|string $failure A status, or 'timeout' / 'network'.
	 * @return void
	 */
	public function test_a_run_stops_at_the_first_failure_that_says_stop( $failure ) {
		$first  = $this->make_post( array(), '1' );
		$second = $this->make_post( array(), '2' );
		$this->mark_and_tick( $first );
		$this->mark_and_tick( $second );

		if ( is_int( $failure ) ) {
			$this->http->queue( 'content_status', $failure, '{}' );
		} else {
			$this->http->queue_error( 'content_status', 'timeout' === $failure ? 'cURL error 28: Operation timed out' : 'Could not resolve host' );
		}

		$this->reporter->drain();

		$this->assertSame( 1, $this->http->count( 'content_status' ) );
		$this->assertTrue( $this->is_pending( $first ), 'The failed report is kept.' );
		$this->assertTrue( $this->is_pending( $second ), 'The rest wait for the next run.' );
		$this->assertSame( 1, (int) get_post_meta( $first, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
		$this->assertSame( '', (string) get_post_meta( $second, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
	}

	/**
	 * Failures that stop a run.
	 *
	 * @return array<string,array{0:int|string}>
	 */
	public function provide_run_stopping_failures() {
		return array(
			'401'     => array( 401 ),
			'403'     => array( 403 ),
			'408'     => array( 408 ),
			'429'     => array( 429 ),
			'500'     => array( 500 ),
			'502'     => array( 502 ),
			'503'     => array( 503 ),
			'timeout' => array( 'timeout' ),
			'network' => array( 'network' ),
		);
	}

	/**
	 * Busy is about that one post, so the run goes on.
	 *
	 * @return void
	 */
	public function test_a_busy_reply_defers_only_its_post() {
		$first  = $this->make_post( array(), '1' );
		$second = $this->make_post( array(), '2' );
		$this->mark_and_tick( $first );
		$this->mark_and_tick( $second );

		$this->http->queue( 'content_status', 503, '{"error":"busy"}' );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 2, $this->http->count( 'content_status' ) );
		$this->assertTrue( $this->is_pending( $first ) );
		$this->assertSame( 1, (int) get_post_meta( $first, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
		$this->assertFalse( $this->is_pending( $second ) );
	}

	/**
	 * A report CiteCue refuses or doesn't recognize can't be fixed by retrying.
	 *
	 * @dataProvider provide_final_statuses
	 *
	 * @param int $status HTTP status.
	 * @return void
	 */
	public function test_a_400_or_404_clears_the_mark_and_the_run_goes_on( $status ) {
		$first  = $this->make_post( array(), '1' );
		$second = $this->make_post( array(), '2' );
		$this->mark_and_tick( $first );
		$this->mark_and_tick( $second );

		$this->http->queue( 'content_status', $status, '{"error":"nope"}' );
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertSame( 2, $this->http->count( 'content_status' ) );
		$this->assertFalse( $this->is_pending( $first ) );
		$this->assertFalse( $this->is_pending( $second ) );
		$this->assertSame( 0, Citecue_Status_Reporter::given_up()['count'] );
	}

	/**
	 * Statuses that end an entry without a retry.
	 *
	 * @return array<string,array{0:int}>
	 */
	public function provide_final_statuses() {
		return array(
			'400' => array( 400 ),
			'404' => array( 404 ),
		);
	}

	/**
	 * Retries at 1, 5, 15 and 30 minutes with up to 30% jitter; the fifth
	 * failure gives the report up and counts it.
	 *
	 * @return void
	 */
	public function test_retries_follow_the_schedule_and_the_fifth_failure_gives_up() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->http->queue( 'content_status', 500, '{}' );

		foreach ( array( 60, 300, 900, 1800 ) as $attempt => $delay ) {
			$this->reporter->drain();
			$not_before = (int) get_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, true );
			$this->assertSame( $attempt + 1, (int) get_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
			$this->assertGreaterThanOrEqual( $this->now + $delay, $not_before );
			$this->assertLessThanOrEqual( $this->now + (int) ceil( $delay * 1.3 ), $not_before );
			$this->now = $not_before;
		}

		$this->assertSame( 0, Citecue_Status_Reporter::given_up()['count'] );

		$this->reporter->drain();

		$this->assertSame( 5, $this->http->count( 'content_status' ) );
		$this->assertFalse( $this->is_pending( $id ), 'After the fourth retry the report is dropped.' );
		$this->assertSame(
			array(
				'count' => 1,
				'last'  => $this->now,
			),
			Citecue_Status_Reporter::given_up()
		);
	}

	/**
	 * @dataProvider provide_retry_after
	 *
	 * @param string $header   Retry-After header.
	 * @param int    $expected Expected wait in seconds at least (and at most this plus jitter room).
	 * @param bool   $exact    Whether the wait is exactly this (the cap or a floor above the jitter).
	 * @return void
	 */
	public function test_retry_after_is_a_floor_capped_at_an_hour( $header, $expected, $exact ) {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->http->queue( 'content_status', 503, '{"error":"disabled"}', array( 'Retry-After' => $header ) );

		$this->reporter->drain();

		$wait = (int) get_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, true ) - $this->now;
		if ( $exact ) {
			$this->assertSame( $expected, $wait );
		} else {
			$this->assertGreaterThanOrEqual( $expected, $wait );
		}
	}

	/**
	 * Retry-After shapes.
	 *
	 * @return array<string,array{0:string,1:int,2:bool}>
	 */
	public function provide_retry_after() {
		return array(
			'seconds above the schedule' => array( '1800', 1800, true ),
			'capped at an hour'          => array( '86400', 3600, true ),
			'below the schedule'         => array( '5', 60, false ),
			'http date'                  => array( gmdate( 'D, d M Y H:i:s', self::T0 + 900 ) . ' GMT', 900, true ),
			'nonsense'                   => array( 'soon', 60, false ),
		);
	}

	/**
	 * @return void
	 */
	public function test_the_next_run_is_scheduled_at_the_earliest_not_before_time() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->http->queue( 'content_status', 503, '{"error":"disabled"}', array( 'Retry-After' => '1800' ) );

		$this->reporter->drain();

		$this->assertSame( self::T0 + 1800, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * Nothing left means nothing scheduled.
	 *
	 * @return void
	 */
	public function test_nothing_is_scheduled_when_nothing_remains() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->reply_ok();
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );

		$this->reporter->drain();

		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * A change that lands while the report is on the wire is a different change
	 * from the one being sent, and must still be sent.
	 *
	 * @return void
	 */
	public function test_a_change_during_an_in_flight_report_survives_a_success() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->during_the_request(
			function () use ( $id ) {
				$this->reporter->mark( $id );
			}
		);
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertTrue( $this->is_pending( $id ) );
	}

	/**
	 * @return void
	 */
	public function test_a_change_during_an_in_flight_report_survives_a_failure() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->during_the_request(
			function () use ( $id ) {
				$this->reporter->mark( $id );
			}
		);
		$this->http->queue( 'content_status', 500, '{}' );

		$this->reporter->drain();

		$this->assertTrue( $this->is_pending( $id ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, true ), 'The new change is not delayed by the old failure.' );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, true ) );
	}

	/**
	 * @return void
	 */
	public function test_a_failed_report_that_changed_meanwhile_is_not_given_up() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		update_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, 4 );
		$this->during_the_request(
			function () use ( $id ) {
				$this->reporter->mark( $id );
			}
		);
		$this->http->queue( 'content_status', 500, '{}' );

		$this->reporter->drain();

		$this->assertTrue( $this->is_pending( $id ) );
		$this->assertSame( 0, Citecue_Status_Reporter::given_up()['count'] );
	}

	/**
	 * A new change is sent at the next run even when an older one was backing
	 * off.
	 *
	 * @return void
	 */
	public function test_a_new_change_clears_the_backoff() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->http->queue( 'content_status', 500, '{}' );
		$this->reply_ok();
		$this->reporter->drain();
		$this->assertNotSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, true ) );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);

		$this->reporter->drain();

		$this->assertSame( 2, $this->http->count( 'content_status' ), 'Sent without waiting for the backoff.' );
		$this->assertFalse( $this->is_pending( $id ) );
	}

	// ---------------------------------------------------------------------
	// What the reply changes.
	// ---------------------------------------------------------------------

	/**
	 * @return void
	 */
	public function test_the_reported_values_are_stored_only_for_a_reply_that_is_not_ignored() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->mark( $id );
		$this->reply_ok( 'ignored', array( 'reason' => 'foreign_site' ) );
		$this->reply_ok( 'none' );

		$this->reporter->drain();

		$this->assertFalse( $this->is_pending( $id ), 'An ignored report is still finished.' );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_EDITED, true ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_PERMALINK, true ) );

		$this->reporter->mark( $id );
		$this->reporter->drain();

		$this->assertSame( '0', (string) get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_EDITED, true ) );
		$this->assertSame( get_permalink( $id ), get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_PERMALINK, true ) );
	}

	/**
	 * @return void
	 */
	public function test_a_post_that_went_out_of_sync_catches_its_counter_up_once() {
		$id = $this->make_post();
		update_post_meta( $id, Citecue_Status_Reporter::META_SEQ, 3 );
		$this->reporter->mark( $id );
		$this->reply_ok(
			'ignored',
			array(
				'reason'       => 'out_of_order',
				'recorded_seq' => 10,
			)
		);

		$this->reporter->drain();

		$this->assertSame( 4, $this->sent( 0 )['seq'] );
		$this->assertSame( 10, $this->reporter->current_seq( $id ) );
		$this->assertTrue( $this->is_pending( $id ), 'The entry is kept so the current state goes out again.' );

		$this->now += 60;
		$this->reporter->drain();

		$this->assertSame( 11, $this->sent( 1 )['seq'] );

		$this->assertFalse( $this->is_pending( $id ), 'Out of order again after catching up: once is all an entry gets.' );
		$this->assertSame( 2, $this->http->count( 'content_status' ) );
	}

	/**
	 * Out of order with a lower recorded_seq is just a report that lost a race.
	 *
	 * @return void
	 */
	public function test_out_of_order_without_a_higher_recorded_sequence_is_final() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->reply_ok(
			'ignored',
			array(
				'reason'       => 'out_of_order',
				'recorded_seq' => 0,
			)
		);

		$this->reporter->drain();

		$this->assertFalse( $this->is_pending( $id ) );
		$this->assertSame( 1, $this->reporter->current_seq( $id ) );
	}

	/**
	 * @return void
	 */
	public function test_a_stored_delete_report_catches_up_once_too() {
		$id = $this->make_post();
		wp_delete_post( $id, true );
		$name = 'citecue_deleted_report_' . $id;
		$this->reply_ok(
			'ignored',
			array(
				'reason'       => 'out_of_order',
				'recorded_seq' => 10,
			)
		);

		$this->reporter->drain();

		$stored = get_option( $name );
		$this->assertIsArray( $stored );
		$this->assertSame( 11, $stored['report']['seq'] );

		$this->now += 60;
		$this->reporter->drain();

		$this->assertSame( 11, $this->sent( 1 )['seq'] );
		$this->assertFalse( get_option( $name ) );
	}

	// ---------------------------------------------------------------------
	// post_updated and wp_after_insert_post: edits and new addresses.
	// ---------------------------------------------------------------------

	/**
	 * @return void
	 */
	public function test_an_edit_of_a_live_post_is_reported_once() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->after_push( $id );

		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Only the title',
			)
		);
		$this->assertFalse( $this->is_pending( $id ), 'The text is still what CiteCue sent.' );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Edited by hand</p>',
			)
		);
		$this->assertTrue( $this->is_pending( $id ) );

		$this->reply_ok();
		$this->reporter->drain();
		$this->assertTrue( $this->sent()['edited'] );
		$this->assertSame( '1', get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_EDITED, true ) );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Edited by hand again</p>',
			)
		);
		$this->assertFalse( $this->is_pending( $id ), 'Still edited, and CiteCue already knows.' );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Original 1</p>',
			)
		);
		$this->assertTrue( $this->is_pending( $id ), 'Back to the stored content: the line must clear.' );
	}

	/**
	 * @return void
	 */
	public function test_a_new_address_for_a_live_post_is_reported_once() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->after_push( $id );

		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'a-new-slug',
			)
		);
		$this->assertTrue( $this->is_pending( $id ) );

		$this->reply_ok();
		$this->reporter->drain();
		$this->assertStringContainsString( 'a-new-slug', $this->sent()['permalink'] );

		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Another save',
			)
		);
		$this->assertFalse( $this->is_pending( $id ) );
	}

	/**
	 * The block editor saves through REST, which writes the categories only
	 * after post_updated fired; with %category% in the permalinks, a new
	 * category alone is a new address.
	 *
	 * @return void
	 */
	public function test_a_new_category_saved_through_rest_is_a_new_address() {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$old = self::factory()->category->create( array( 'slug' => 'old-cat' ) );
		$new = self::factory()->category->create( array( 'slug' => 'new-cat' ) );
		$id  = $this->make_post(
			array(
				'post_status'   => 'publish',
				'post_category' => array( $old ),
			)
		);
		$this->reporter->after_push( $id );
		$this->assertStringContainsString( 'old-cat', get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_PERMALINK, true ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$request->set_param( 'categories', array( $new ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $this->is_pending( $id ) );
		$this->reply_ok();
		$this->reporter->drain();
		$this->assertStringContainsString( 'new-cat', $this->sent()['permalink'] );
	}

	/**
	 * An edit undone while the report of the edit is in flight: the undo
	 * matches what was last acknowledged, but not what is being sent, so it
	 * must go out too.
	 *
	 * @return void
	 */
	public function test_an_edit_undone_while_its_report_is_in_flight_is_reported() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->after_push( $id );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Edited by hand</p>',
			)
		);
		$fired = false;
		$this->during_the_request(
			function () use ( $id, &$fired ) {
				if ( $fired ) {
					return;
				}
				$fired = true;
				wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => '<p>Original 1</p>',
					)
				);
			}
		);
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertTrue( $this->sent()['edited'] );
		$this->assertTrue( $this->is_pending( $id ), 'The undo still has to reach CiteCue.' );
		$this->reply_ok();
		$this->now += HOUR_IN_SECONDS;
		$this->reporter->drain();
		$this->assertFalse( $this->sent( 1 )['edited'] );
	}

	/**
	 * The same for an address changed back while the new one is in flight.
	 *
	 * @return void
	 */
	public function test_a_slug_changed_back_while_its_report_is_in_flight_is_reported() {
		$id = $this->make_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'first-slug',
			)
		);
		$this->reporter->after_push( $id );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'second-slug',
			)
		);
		$fired = false;
		$this->during_the_request(
			function () use ( $id, &$fired ) {
				if ( $fired ) {
					return;
				}
				$fired = true;
				wp_update_post(
					array(
						'ID'        => $id,
						'post_name' => 'first-slug',
					)
				);
			}
		);
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertStringContainsString( 'second-slug', $this->sent()['permalink'] );
		$this->assertTrue( $this->is_pending( $id ), 'The old address is back and CiteCue must hear it.' );
	}

	/**
	 * A category changed back through REST while the new address is in
	 * flight: the post's own before-state can't show it (an address is built
	 * from the terms as they are now), so the in-flight report must not count.
	 *
	 * @return void
	 */
	public function test_a_category_changed_back_while_its_report_is_in_flight_is_reported() {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$old = self::factory()->category->create( array( 'slug' => 'old-cat' ) );
		$new = self::factory()->category->create( array( 'slug' => 'new-cat' ) );
		$id  = $this->make_post(
			array(
				'post_status'   => 'publish',
				'post_category' => array( $old ),
			)
		);
		$this->reporter->after_push( $id );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$save_categories = function ( $categories ) use ( $id ) {
			$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
			$request->set_param( 'categories', $categories );
			return rest_do_request( $request )->get_status();
		};
		$this->assertSame( 200, $save_categories( array( $new ) ) );
		$fired = false;
		$this->during_the_request(
			function () use ( $old, $save_categories, &$fired ) {
				if ( ! $fired ) {
					$fired = true;
					$save_categories( array( $old ) );
				}
			}
		);
		$this->reply_ok();

		$this->reporter->drain();

		$this->assertStringContainsString( 'new-cat', $this->sent()['permalink'] );
		$this->assertTrue( $this->is_pending( $id ), 'The old address is back and CiteCue must hear it.' );
		$this->reply_ok();
		$this->now += HOUR_IN_SECONDS;
		$this->reporter->drain();
		$this->assertStringContainsString( 'old-cat', $this->sent( 1 )['permalink'] );
	}

	/**
	 * A REST save stores the text first; if a later step fails (a term, meta
	 * or extra field), wp_after_insert_post never fires, but the edit is
	 * saved and must still be reported.
	 *
	 * @return void
	 */
	public function test_an_edit_saved_through_rest_is_reported_even_when_a_later_step_fails() {
		global $wp_rest_additional_fields;
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->after_push( $id );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_rest_field(
			'post',
			'citecue_test_failing_field',
			array(
				'update_callback' => static function () {
					return new WP_Error( 'citecue_test', 'This field never saves.' );
				},
			)
		);

		try {
			$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
			$request->set_param( 'content', '<p>Edited in the block editor</p>' );
			$request->set_param( 'citecue_test_failing_field', 'x' );
			$response = rest_do_request( $request );
		} finally {
			unset( $wp_rest_additional_fields['post']['citecue_test_failing_field'] );
		}

		$this->assertTrue( $response->is_error(), 'The request failed after the text was stored.' );
		$this->assertStringContainsString( 'Edited in the block editor', get_post( $id )->post_content );
		$this->assertTrue( $this->is_pending( $id ) );
	}

	/**
	 * A draft's address isn't public, so editing a draft says nothing.
	 *
	 * @return void
	 */
	public function test_editing_a_draft_reports_nothing() {
		$id = $this->make_post();

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Edited draft</p>',
			)
		);

		$this->assertFalse( $this->is_pending( $id ) );
	}

	// ---------------------------------------------------------------------
	// Bookkeeping around pushes, disconnects and uninstall.
	// ---------------------------------------------------------------------

	/**
	 * @return void
	 */
	public function test_after_a_push_nothing_is_pending_and_the_reported_values_are_reset() {
		$id = $this->make_post( array( 'post_status' => 'publish' ) );
		$this->reporter->mark( $id );
		update_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, 2 );
		update_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, self::T0 + 500 );
		update_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_EDITED, '1' );

		$this->reporter->after_push( $id );

		$this->assertFalse( $this->is_pending( $id ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_ATTEMPTS, true ) );
		$this->assertSame( '', (string) get_post_meta( $id, Citecue_Status_Reporter::META_NOT_BEFORE, true ) );
		$this->assertSame( '0', get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_EDITED, true ) );
		$this->assertSame( get_permalink( $id ), get_post_meta( $id, Citecue_Status_Reporter::META_REPORTED_PERMALINK, true ) );
	}

	/**
	 * A reconnect may pair a different project, so the old one's reports must
	 * not follow it.
	 *
	 * @return void
	 */
	public function test_disconnecting_clears_pending_marks_and_delete_reports() {
		$pending = $this->make_post( array(), '1' );
		$this->reporter->mark( $pending );
		$deleted = $this->make_post( array(), '2' );
		wp_delete_post( $deleted, true );
		update_option(
			Citecue_Status_Reporter::GIVEN_UP_OPTION,
			array(
				'count' => 2,
				'last'  => self::T0,
			),
			false
		);

		$this->plugin->connect->disconnect();

		$this->assertFalse( $this->is_pending( $pending ) );
		$this->assertFalse( get_option( 'citecue_deleted_report_' . $deleted ) );
		$this->assertSame( 0, Citecue_Status_Reporter::given_up()['count'] );
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_deactivating_clears_the_drain_event() {
		$this->reporter->mark( $this->make_post() );
		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );

		Citecue_Plugin::deactivate();

		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * Uninstall removes the plugin's bookkeeping and leaves the posts.
	 *
	 * @return void
	 */
	public function test_uninstall_removes_report_options_and_meta_but_keeps_the_posts() {
		$kept = $this->make_post( array( 'post_status' => 'publish' ), '1' );
		$this->reporter->mark( $kept );
		$this->reporter->after_push( $kept );
		$this->reporter->build( $kept );
		$deleted = $this->make_post( array(), '2' );
		wp_delete_post( $deleted, true );
		update_option(
			Citecue_Status_Reporter::GIVEN_UP_OPTION,
			array(
				'count' => 1,
				'last'  => self::T0,
			),
			false
		);

		update_option( Citecue_Status_Reporter::SITE_NOT_BEFORE, self::T0, false );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'citecue-ai-auto-fix/citecue.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertFalse( get_option( 'citecue_deleted_report_' . $deleted ) );
		$this->assertFalse( get_option( Citecue_Status_Reporter::GIVEN_UP_OPTION ) );
		$this->assertFalse( get_option( Citecue_Status_Reporter::SITE_NOT_BEFORE ) );
		wp_cache_flush();
		$this->assertSame( '', (string) get_post_meta( $kept, Citecue_Status_Reporter::META_SEQ, true ) );
		$this->assertSame( '', (string) get_post_meta( $kept, Citecue_Status_Reporter::META_REPORTED_PERMALINK, true ) );
		$this->assertSame( '', (string) get_post_meta( $kept, Citecue_Status_Reporter::META_GENERATION, true ) );
		$this->assertSame( 'optp_1', get_post_meta( $kept, '_citecue_external_id', true ), 'The post and its identity stay.' );
		$this->assertSame( 'publish', get_post_status( $kept ) );
	}

	// ---------------------------------------------------------------------
	// Re-arming the drain.
	// ---------------------------------------------------------------------

	/**
	 * @return void
	 */
	public function test_reactivating_schedules_the_drain_for_marks_still_pending() {
		$this->reporter->mark( $this->make_post() );
		Citecue_Plugin::deactivate();
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );

		Citecue_Plugin::activate();

		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_the_daily_sync_re_arms_the_drain_only_when_something_is_pending() {
		$this->http->queue_error( 'crawlers' );
		$this->http->queue_error( 'config' );
		$this->plugin->daily_sync();
		$this->assertFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ), 'Nothing pending: nothing scheduled.' );

		$id = $this->make_post();
		$this->reporter->mark( $id );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );
		$this->plugin->daily_sync();
		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_a_stored_delete_report_alone_re_arms_the_drain() {
		$id = $this->make_post();
		wp_delete_post( $id, true );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );

		$this->reporter->ensure_drain_scheduled();

		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_ensuring_the_drain_leaves_an_existing_event_alone() {
		$this->reporter->mark( $this->make_post() );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );
		wp_schedule_single_event( self::T0 + 900, Citecue_Status_Reporter::DRAIN_HOOK );

		$this->reporter->ensure_drain_scheduled();

		$this->assertSame( self::T0 + 900, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_switching_content_pushes_on_re_arms_the_drain() {
		$this->reporter->mark( $this->make_post() );
		$this->plugin->settings->update( array( 'ingest_enabled' => false ) );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );

		$this->plugin->settings->update( array( 'ingest_enabled' => true ) );

		$this->assertNotFalse( wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * A drain that ran while pushes were off left its retry a day out; turning
	 * pushes back on must not wait for it.
	 *
	 * @return void
	 */
	public function test_switching_content_pushes_on_pulls_a_day_later_drain_forward() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->plugin->settings->update( array( 'ingest_enabled' => false ) );
		// WP-Cron takes the event off the schedule before it runs the drain.
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );
		$this->reporter->drain();
		$this->assertSame( self::T0 + DAY_IN_SECONDS, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );

		$this->plugin->settings->update( array( 'ingest_enabled' => true ) );

		$this->assertSame( self::T0, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * @return void
	 */
	public function test_a_drain_while_reporting_is_off_keeps_the_marks_and_retries_later() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->plugin->settings->update( array( 'ingest_enabled' => false ) );
		wp_clear_scheduled_hook( Citecue_Status_Reporter::DRAIN_HOOK );

		$this->reporter->drain();

		$this->assertSame( 0, $this->http->count( 'content_status' ) );
		$this->assertTrue( $this->is_pending( $id ) );
		$this->assertSame( self::T0 + DAY_IN_SECONDS, wp_next_scheduled( Citecue_Status_Reporter::DRAIN_HOOK ) );
	}

	/**
	 * The drain does nothing once the site is no longer connected.
	 *
	 * @return void
	 */
	public function test_the_drain_sends_nothing_when_not_connected() {
		$id = $this->make_post();
		$this->reporter->mark( $id );
		$this->plugin->settings->update(
			array(
				'api_key'       => '',
				'api_key_clear' => 1,
			)
		);

		$this->reporter->drain();

		$this->assertSame( 0, $this->http->count( 'content_status' ) );
	}
}
