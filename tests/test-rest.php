<?php
/**
 * 헤드리스 REST(qna/v1)·공개 이름 가리기 셀프체크 (v0.14.0).
 *
 * 실행: wp eval-file wp-content/plugins/wp-qna-board/tests/test-rest.php
 *
 * DB 트랜잭션 안에서 공개·비밀 시험 글을 만들고 끝에 ROLLBACK 한다. 알림 메일(pre_wp_mail)·
 * 외부 HTTP(CRM·Turnstile, pre_http_request)는 가로채므로 운영에서 돌려도 흔적이 남지 않는다.
 *
 * 검증
 *  1. 비밀글 상세는 본문·답변 없이 protected=true, 틀린 비밀번호 403, 맞으면 본문
 *  2. 어떤 응답에도 작성자 이메일·연락처가 없다
 *  3. 공개 이름은 첫 글자만(REST·피드·댓글·GraphQL), 관리자 답변·관리자 화면은 원래 이름, 저장값 무변경
 *  4. 작성: 필수값 누락 400, 정상 입력 201 + 카테고리·작성자 메타 저장
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

global $wpdb;
$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ): void {
	if ( ! $ok ) {
		$fail++;
	}
	WP_CLI::log( ( $ok ? '  OK   ' : '  FAIL ' ) . $label );
};
$call = static function ( string $method, string $route, array $params = [] ) {
	$req = new WP_REST_Request( $method, '/qna/v1' . $route );
	foreach ( $params as $k => $v ) {
		$req->set_param( $k, $v );
	}
	return rest_do_request( $req );
};

add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static function () {
	return [ 'headers' => [], 'body' => '{"success":true}', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [] ];
} );

$wpdb->query( 'START TRANSACTION' );
try {
	$cat = get_terms( [ 'taxonomy' => 'inquiry_category', 'hide_empty' => false, 'number' => 1 ] )[0];
	$mk  = static function ( string $title, string $pw ) use ( $cat ): int {
		$id = wp_insert_post( [ 'post_type' => 'inquiry', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => '<p>본문-' . $title . '</p>', 'post_password' => $pw ] );
		wp_set_object_terms( $id, [ $cat->term_id ], 'inquiry_category' );
		update_post_meta( $id, '_inquiry_author_name', '시험자' );
		update_post_meta( $id, '_inquiry_author_email', 'secret-mail@example.com' );
		update_post_meta( $id, '_inquiry_author_phone', '010-9999-0000' );
		return $id;
	};
	$pub  = get_post( $mk( 'rest-selfcheck-public', '' ) );
	$priv = get_post( $mk( 'rest-selfcheck-private', 'pw1234' ) );

	// 1. 비밀글
	$d = $call( 'GET', '/inquiry', [ 'slug' => rawurldecode( $priv->post_name ) ] )->get_data();
	$check( '비밀글 상세 protected=true', ! empty( $d['protected'] ) );
	$check( '비밀글 상세에 본문 없음', ! isset( $d['content'] ) && ! isset( $d['answers'] ) );
	$r = $call( 'POST', '/inquiry/' . $priv->ID . '/unlock', [ 'password' => 'wrong' ] );
	$check( '틀린 비밀번호 403', $r->get_status() === 403 );
	$r = $call( 'POST', '/inquiry/' . $priv->ID . '/unlock', [ 'password' => 'pw1234' ] );
	$check( '맞는 비밀번호 → 본문', $r->get_status() === 200 && strpos( (string) $r->get_data()['content'], '본문-rest-selfcheck-private' ) !== false );
	$p = $call( 'GET', '/inquiry', [ 'slug' => rawurldecode( $pub->post_name ) ] )->get_data();
	$check( '공개글 상세 → 본문', strpos( (string) ( $p['content'] ?? '' ), '본문-rest-selfcheck-public' ) !== false );

	// 2. 연락처 비노출
	$all = wp_json_encode( [ $d, $r->get_data(), $p, $call( 'GET', '/inquiries' )->get_data() ] );
	$check( '응답에 이메일·연락처 없음', strpos( $all, 'secret-mail@example.com' ) === false && strpos( $all, '010-9999-0000' ) === false );

	// 3. 이름 가리기
	foreach ( [ '홍길동' => '홍○○', ' 이 근수' => '이○○', '김' => '김○○', 'Daniel Kim' => 'D○○', 'a@b.com' => 'a○○', '★학생' => '학○○', '&lt;b&gt;박' => 'b○○', '익명' => '익명', '' => '익명', '***' => '익명', "\xff" => '익명' ] as $in => $out ) {
		$check( '이름 "' . esc_html( (string) $in ) . '" → ' . $out, inquiry_board_mask_name( (string) $in ) === $out );
	}
	$mkc = static fn( int $pid, string $name, bool $admin ) => (int) wp_insert_comment( [ 'comment_post_ID' => $pid, 'comment_author' => $name, 'comment_content' => 'gql-비밀답변', 'comment_approved' => 1, 'comment_type' => 'comment', 'comment_meta' => $admin ? [ '_is_admin_reply' => 1 ] : [] ] );
	$c1  = $mkc( $pub->ID, '시험자', false );
	$c2  = $mkc( $pub->ID, '담당컨설턴트', true );
	$c3  = $mkc( $priv->ID, '시험자', false );
	$p   = $call( 'GET', '/inquiry', [ 'slug' => rawurldecode( $pub->post_name ) ] )->get_data();
	$u   = $call( 'POST', '/inquiry/' . $priv->ID . '/unlock', [ 'password' => 'pw1234' ] )->get_data();
	$check( 'REST 상세·답글 가림, 관리자 답변 이름 유지', $p['author'] === '시○○' && array_column( $p['answers'], 'author' ) === [ '시○○', '담당컨설턴트' ] );
	$check( 'REST 어디에도 전체 이름 없음', strpos( wp_json_encode( [ $p, $u, $d, $call( 'GET', '/inquiries' )->get_data() ], JSON_UNESCAPED_UNICODE ), '시험자' ) === false );
	$check( '댓글 피드 이름 가림', get_comment_author( $c1 ) === '시○○' && strpos( get_comment_author( $c2 ), '담당컨설턴트' ) === 0 );
	$GLOBALS['post'] = $pub;
	setup_postdata( $pub );
	$check( '글 피드 이름 가림', get_the_author() === '시○○' );
	$check( '저장값 무변경', get_post_meta( $pub->ID, '_inquiry_author_name', true ) === '시험자' && get_comment( $c1 )->comment_author === '시험자' );
	if ( function_exists( 'graphql' ) ) {
		$g = wp_json_encode( graphql( [ 'query' => '{comments(first:100){nodes{databaseId content author{node{name}}}}}' ] ), JSON_UNESCAPED_UNICODE );
		$check( 'GraphQL 에 inquiry 답변 없음', strpos( $g, 'gql-비밀답변' ) === false && strpos( $g, '"databaseId":' . $c3 ) === false );
	}
	$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
	wp_set_current_user( (int) $admins[0] );
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	set_current_screen( 'edit-inquiry' );
	$check( '관리자 화면은 전체 이름', is_admin() && get_the_author() === '시험자' && get_comment_author( $c1 ) === '시험자' );
	wp_set_current_user( 0 );
	$check( '관리자 화면 경로라도 비로그인은 가림', get_the_author() === '시○○' );
	unset( $GLOBALS['current_screen'] );

	// 4. 작성
	$ts = ( time() - 10 ) . '.' . hash_hmac( 'sha256', (string) ( time() - 10 ), inquiry_board_get_secret() );
	$r  = $call( 'POST', '/inquiries', [ 'inquiry_ts' => $ts, 'cf-turnstile-response' => 'x' ] );
	$check( '필수값 누락 400', $r->get_status() === 400 );
	delete_transient( 'inq_form_' . md5( inquiry_board_get_client_ip() ) );
	$r = $call( 'POST', '/inquiries', [
		'inquiry_ts' => $ts, 'cf-turnstile-response' => 'x', 'inquiry_title' => 'rest-selfcheck-new', 'inquiry_content' => '내용',
		'inquiry_author' => '새작성자', 'inquiry_email' => 'new@example.com', 'inquiry_phone' => '01012345678',
		'inquiry_category' => $cat->slug, 'inquiry_visibility' => 'private', 'inquiry_password' => 'abcd', 'inquiry_privacy_consent' => '1',
	] );
	$id = (int) ( $r->get_data()['id'] ?? 0 );
	$check( '정상 작성 201', $r->get_status() === 201 && $id > 0 );
	$check( '작성 글 메타·비밀번호·카테고리', $id && get_post_meta( $id, '_inquiry_author_phone', true ) === '010-1234-5678'
		&& get_post( $id )->post_password === 'abcd' && has_term( $cat->term_id, 'inquiry_category', $id ) );
	delete_transient( 'inq_form_' . md5( inquiry_board_get_client_ip() ) );
	delete_transient( 'inq_unlock_' . md5( inquiry_board_get_client_ip() ) );
} finally {
	$wpdb->query( 'ROLLBACK' );
}

WP_CLI::log( $fail ? "FAIL {$fail}건" : '전부 통과' );
