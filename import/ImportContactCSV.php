<?php
/**
 * Contact CSV importer — matches the export_contacts.php column layout.
 *
 * CSV column layout (0-based, header row skipped by loader):
 *   0  title        Contact name — informational for a business row (also lc.title
 *                   directly, matching export_contacts.php's own title column) and for a
 *                   person row too, but a person is actually matched via person_name
 *                   below, not this column — lc.title itself stores the plain "Surname,
 *                   Prefix Forename" sort form, not the "Prefix Forename Surname" form
 *                   this column and export_contacts.php's title column both carry.
 *   1  type         xref item code: P01/P02 (person types), B01–B04 (business types) —
 *                   see contact/admin/schema_inc.php's 'type' group for the current list
 *   2  person_name  Pipe-separated name for a person row: prefix|forename|surname|suffix —
 *                   also the match key (via ContactPerson::buildSortTitle()), not title.
 *   3  scref        SCREF xkey (stock source reference / short code)
 *   4  phone        #P xkey
 *   5  address      #C xkey_ext (full address text)
 *   6  postcode     #C xkey
 *   7  fax          #F xkey
 *   8  website      #W xkey_ext (URLs exceed xkey C(32))
 *   9  email        #E xkey_ext (addresses exceed xkey C(32))
 *  10  accno        ACCNO xkey
 *
 * Existing contacts are matched by title (business) or person_name (person), then
 * updated in place. New contacts are created via Contact::store() — liberty handles all
 * required fields.
 *
 * @package contact
 */

namespace Bitweaver\Liberty;

use Bitweaver\Contact\Contact;
use Bitweaver\Contact\ContactPerson;
use Bitweaver\Contact\ContactBusiness;

/**
 * Replace any existing xref row(s) for ($contact, $item) with a single fresh one if
 * either $xkey or $xkeyExt is non-empty. Goes through LibertyXref::store()/stepXref()
 * (via Contact::storeXref()/stepXref()) rather than hitting Xref directly.
 *
 * @param \Bitweaver\Contact\Contact $contact  Already loaded (mXrefInfo populated).
 * @param string                     $item     xref item code (e.g. '#P', 'SCREF').
 * @param string                     $xkey     Short key value (truncated to 32 chars).
 * @param string                     $xkeyExt  Extended value (truncated to 250 chars).
 */
function contactCsvUpsertXref( \Bitweaver\Contact\Contact $contact, string $item, string $xkey = '', string $xkeyExt = '' ): void {
	foreach( $contact->mXrefInfo->findByItem( $item ) as $xrefId ) {
		$stepHash = [ 'xref_id' => $xrefId, 'expunge' => 3 ];
		$contact->stepXref( $stepHash );
	}
	if( $xkey !== '' || $xkeyExt !== '' ) {
		$xrefHash = [
			'content_id' => $contact->mContentId,
			'item'       => $item,
			'xkey'       => $xkey    !== '' ? substr( $xkey,    0, 32  ) : '',
			'xkey_ext'   => $xkeyExt !== '' ? substr( $xkeyExt, 0, 250 ) : '',
			'fAddXref'   => 1,
		];
		$contact->storeXref( $xrefHash );
	}
}

/**
 * Import or update a single contact from a CSV row.
 *
 * Looks up the contact by lc.title; creates a new record if not found.
 * Calls Contact::store() then upserts all xref items (SCREF, #P, #C, #F, #W, #E, ACCNO).
 * 10-digit all-digit phone/fax values have a leading zero prepended (Excel strips it).
 *
 * @param  array $row     0-based column values; see file header for column layout.
 * @param  int   $rowNum  1-based row number used in error messages.
 * @return array{loaded:int, updated:int, skipped:int, errors:string[]}
 */
function contactCsvImportRow( array $row, int $rowNum ): array {
	global $gBitDb;

	$result = [ 'loaded' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [] ];

	$title      = trim( $row[0]  ?? '' );
	$type       = trim( $row[1]  ?? '' );
	$personName = trim( $row[2]  ?? '' );
	$scref      = trim( $row[3]  ?? '' );
	$phone      = trim( $row[4]  ?? '' );
	// Restore leading zero stripped by Excel on 10-digit UK numbers
	if( strlen( $phone ) === 10 && ctype_digit( $phone ) ) {
		$phone = '0' . $phone;
	}
	$address    = trim( $row[5]  ?? '' );
	$postcode   = trim( $row[6]  ?? '' );
	$fax        = trim( $row[7]  ?? '' );
	if( strlen( $fax ) === 10 && ctype_digit( $fax ) ) {
		$fax = '0' . $fax;
	}
	$website    = trim( $row[8]  ?? '' );
	$email      = trim( $row[9]  ?? '' );
	$accno      = trim( $row[10] ?? '' );

	if( empty( $title ) ) {
		$result['skipped']++;
		return $result;
	}

	// --- Find existing or create new via Contact subclass ---
	$isPerson = ( $type !== '' && $type[0] === 'P' );

	// A person row's title column is the reassembled display name, but lc.title
	// itself stores the plain "Surname, Prefix Forename" sort form (see
	// ContactPerson.php's own docblock) — parse person_name up front and build
	// the same sort title ContactPerson::verify() would, then match on that
	// directly instead of a full-table-scan reformatting every candidate.
	if( $isPerson ) {
		[ $prefix, $forename, $surname, $suffix ] = array_pad( explode( '|', $personName, 4 ), 4, '' );
		$contentId = $gBitDb->getOne(
			"SELECT `content_id` FROM `" . BIT_DB_PREFIX . "liberty_content`
			 WHERE `content_type_guid` = 'contactperson' AND `title` = ?",
			[ ContactPerson::buildSortTitle( $prefix, $forename, $surname, $suffix ) ]
		);
	} else {
		$contentId = $gBitDb->getOne(
			"SELECT `content_id` FROM `" . BIT_DB_PREFIX . "liberty_content`
			 WHERE `content_type_guid` IN ('contactbusiness','contact') AND `title` = ?",
			[ $title ]
		);
	}

	$contact = $isPerson ? new ContactPerson( null, $contentId ?: null ) : new ContactBusiness( null, $contentId ?: null );
	if( $contentId ) {
		$contact->load();
	}

	$pHash = [
		'title'       => $title,
		'edit'        => '',
		'format_guid' => 'bithtml',
	];
	if( $contentId ) {
		$pHash['content_id'] = $contentId;
	}

	if( !empty( $type ) && ( $type[0] === 'P' || $type[0] === 'B' ) ) {
		$pHash['contact_types'] = [ $type ];
		if( $isPerson ) {
			// Already parsed above, for the by-title match. ContactPerson::verify()
			// rebuilds title from these; Contact::store() persists them as JSON on
			// the NAME xref item.
			[ $pHash['prefix'], $pHash['forename'], $pHash['surname'], $pHash['suffix'] ] = [ $prefix, $forename, $surname, $suffix ];
		}
	}

	if( !$contact->store( $pHash ) ) {
		$result['skipped']++;
		$result['errors'][] = "Row $rowNum: failed to store '$title': " . implode( ', ', $contact->mErrors ?? [] );
		return $result;
	}

	$contentId ? $result['updated']++ : $result['loaded']++;
	$contentId = $contact->mContentId;

	// Contact::store() only writes type tags when the edit form posts fContactTypesSubmitted, so the type
	// column is applied here: the contact must carry that tag, added when missing, other tags never removed.
	if( !empty( $type ) && ( $type[0] === 'P' || $type[0] === 'B' ) ) {
		$hasType = $gBitDb->getOne(
			"SELECT `xref_id` FROM `" . BIT_DB_PREFIX . "liberty_xref`
			 WHERE `content_id` = ? AND `item` = ? AND `end_date` IS NULL",
			[ $contentId, $type ]
		);
		if( !$hasType ) {
			$typeHash = [ 'content_id' => $contentId, 'item' => $type, 'fAddXref' => 1 ];
			if( !$contact->storeXref( $typeHash ) ) {
				$result['errors'][] = "Row $rowNum: could not add type $type to '$title'";
			}
		}
	}

	// --- Remaining xref items ---
	contactCsvUpsertXref( $contact, 'SCREF', $scref );
	contactCsvUpsertXref( $contact, '#P',    $phone );
	contactCsvUpsertXref( $contact, '#C',    $postcode, $address );
	contactCsvUpsertXref( $contact, '#F',    $fax );
	contactCsvUpsertXref( $contact, '#W',    '', $website );
	contactCsvUpsertXref( $contact, '#E',    '', $email );
	contactCsvUpsertXref( $contact, 'ACCNO', $accno );

	return $result;
}
