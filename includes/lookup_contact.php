<?php
/**
 * JSON autocomplete endpoint — returns contacts matching ?q= by title or SCREF short name.
 *
 * @package contact
 */

namespace Bitweaver\Contact;

use Bitweaver\Liberty\LibertyContent;

require_once '../../kernel/includes/setup_inc.php';

global $gBitUser, $gBitDb;

if( !$gBitUser->hasPermission( 'p_contact_view' ) ) {
	header( 'Content-Type: application/json' );
	echo '[]';
	exit;
}

// setup_inc.php runs every $_GET value through htmlspecialchars() (KernelTools::detoxify), so a typed "B & Q" arrives as
// "B &amp; Q" and matches no title. Undo that for the search text: it only ever goes to the database as a bound parameter.
$q = trim( htmlspecialchars_decode( $_GET['q'] ?? '', ENT_NOQUOTES ) );
if( strlen( $q ) < 2 ) {
	header( 'Content-Type: application/json' );
	echo '[]';
	exit;
}

// Optional ?type= narrows to a single content_type_guid (e.g. 'contactperson' for a
// picker that should only ever offer people, not businesses) — defaults to both.
$type = $_GET['type'] ?? '';
$types = in_array( $type, [ 'contactperson', 'contactbusiness' ], true )
	? [ $type ]
	: [ 'contactperson', 'contactbusiness' ];

// Optional ?list= narrows to contacts holding a managed-list entry: 'stock' (any entry of the stock list) or
// 'stock:pcb' (that entry and the ones below it). Only a list some xref item defines is accepted.
$list = trim( (string)( $_GET['list'] ?? '' ) );
if( $list !== '' ) {
	$listName = explode( ':', $list, 2 )[0];
	if( !$gBitDb->getOne( "SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref_item` WHERE `item` = ? AND `template` = 'list'", [ $listName ] ) ) {
		$list = '';
	}
}

// title is already the plain surname-led display form straight from the DB
// for a person record (see ContactPerson.php's own docblock), same as a
// business's own plain title — no reformatting needed. Still queried per
// type rather than one combined IN() call, in case a caller-specific tweak
// (e.g. a person-only vs business-only label difference) is ever needed here.
$rows = [];
foreach( $types as $searchType ) {
	foreach( LibertyContent::lookupTitles( [ $searchType ], $q, 'SCREF', 30, $list ) as $row ) {
		$row['scref'] = $row['xkey'];
		unset( $row['xkey'] );
		$rows[] = $row;
	}
}
usort( $rows, fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
$rows = array_slice( $rows, 0, 30 );

header( 'Content-Type: application/json' );
echo json_encode( $rows );
exit;
