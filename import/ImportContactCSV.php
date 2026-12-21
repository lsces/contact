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
 *                   see contact/admin/schema_inc.php's 'type' group for the current list.
 *                   Several types for one contact: separate them with '|' (e.g. B02|B03).
 *   2  person_name  Pipe-separated name for a person row: prefix|forename|surname|suffix —
 *                   also the match key (via ContactPerson::buildSortTitle()), not title.
 *   3  scref        SCREF xkey (stock source reference / short code)
 *   4  phone        #P xkey (several numbers: separate with '|', one xref row each)
 *   5  address      #C xkey_ext (full address text)
 *   6  postcode     #C xkey
 *   7  fax          #F xkey (several: '|')
 *   8  website      #W xkey_ext (URLs exceed xkey C(32); several: '|')
 *   9  email        #E xkey_ext (addresses exceed xkey C(32); several: '|')
 *  10  accno        ACCNO xkey
 *  11  vat_no       VAT_NO xkey
 *
 * A '|' is only a separator in those cells (the address column is a single value). Columns
 * after 11 are ignored, so a sheet can carry its own notes beside the data.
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
 * Splits a cell holding several values separated by '|' into a trimmed list, empty parts dropped.
 *
 * @param  string $cell
 * @return string[]
 */
function contactCsvList( string $cell ): array {
	return array_values( array_filter( array_map( 'trim', explode( '|', $cell ) ), 'strlen' ) );
}

/**
 * Normalises a UK telephone/fax number to the stored form: digits only with the leading 0
 * (spaces, hyphens, dots and brackets removed; "+44 (0)..." and "0044..." become "0..."; a 10-digit
 * number that lost its 0 in a spreadsheet gets it back). Any other international number keeps its
 * "+" and digits. Anything with letters or odd characters is returned trimmed and otherwise untouched.
 */
function contactCsvPhone( string $number ): string {
	$n = trim( $number );
	if( $n === '' ) {
		return '';
	}
	$compact = str_replace( '(0)', '', $n );
	$compact = preg_replace( '/[\s().-]+/', '', $compact );
	if( !preg_match( '/^\+?\d+$/', $compact ) ) {
		return $n;
	}
	if( str_starts_with( $compact, '0044' ) ) {
		$compact = '+44' . substr( $compact, 4 );
	}
	if( str_starts_with( $compact, '+44' ) ) {
		return '0' . substr( $compact, 3 );
	}
	if( $compact[0] === '+' ) {
		return $compact;
	}
	return ( strlen( $compact ) === 10 && $compact[0] !== '0' ) ? '0' . $compact : $compact;
}

/**
 * Like contactCsvUpsertXref() for an item that may hold several values: every existing row of the item
 * is stepped off, then one new row is written per value ($ext puts the value in xkey_ext instead of xkey).
 *
 * @param \Bitweaver\Contact\Contact $contact Already loaded (mXrefInfo populated).
 * @param string[]                     $values
 */
function contactCsvUpsertXrefList( \Bitweaver\Contact\Contact $contact, string $item, array $values, bool $ext = false ): void {
	foreach( $contact->mXrefInfo->findByItem( $item ) as $xrefId ) {
		$stepHash = [ 'xref_id' => $xrefId, 'expunge' => 3 ];
		$contact->stepXref( $stepHash );
	}
	foreach( $values as $value ) {
		$xrefHash = [
			'content_id' => $contact->mContentId,
			'item'       => $item,
			'xkey'       => $ext ? '' : substr( $value, 0, 32 ),
			'xkey_ext'   => $ext ? substr( $value, 0, 250 ) : '',
			'fAddXref'   => 1,
		];
		$contact->storeXref( $xrefHash );
	}
}

/**
 * Import or update a single contact from a CSV row.
 *
 * Looks up the contact by lc.title; creates a new record if not found.
 * Calls Contact::store() then upserts all xref items (SCREF, #P, #C, #F, #W, #E, ACCNO, VAT_NO).
 * Phone/fax values are normalised by contactCsvPhone() (digits only, leading 0, no +44).
 * The type, phone, fax, website and email cells may each hold several '|'-separated values.
 *
 * @param  array $row     0-based column values; see file header for column layout.
 * @param  int   $rowNum  1-based row number used in error messages.
 * @return array{loaded:int, updated:int, skipped:int, errors:string[]}
 */
function contactCsvImportRow( array $row, int $rowNum ): array {
	global $gBitDb;

	$result = [ 'loaded' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [] ];

	$title      = trim( $row[0]  ?? '' );
	$types      = contactCsvList( (string)( $row[1] ?? '' ) );
	$type       = $types[0] ?? '';
	$personName = trim( $row[2]  ?? '' );
	$scref      = trim( $row[3]  ?? '' );
	$phones     = array_map( 'Bitweaver\Liberty\contactCsvPhone', contactCsvList( (string)( $row[4] ?? '' ) ) );
	$address    = trim( $row[5]  ?? '' );
	$postcode   = trim( $row[6]  ?? '' );
	$faxes      = array_map( 'Bitweaver\Liberty\contactCsvPhone', contactCsvList( (string)( $row[7] ?? '' ) ) );
	$websites   = contactCsvList( (string)( $row[8] ?? '' ) );
	$emails     = contactCsvList( (string)( $row[9] ?? '' ) );
	$accno      = trim( $row[10] ?? '' );
	$vatNo      = trim( $row[11] ?? '' );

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

	$types = array_values( array_filter( $types, static fn( string $t ): bool => $t[0] === 'P' || $t[0] === 'B' ) );
	if( $types ) {
		$pHash['contact_types'] = $types;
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
	foreach( $types as $oneType ) {
		$hasType = $gBitDb->getOne(
			"SELECT `xref_id` FROM `" . BIT_DB_PREFIX . "liberty_xref`
			 WHERE `content_id` = ? AND `item` = ? AND `end_date` IS NULL",
			[ $contentId, $oneType ]
		);
		if( !$hasType ) {
			$typeHash = [ 'content_id' => $contentId, 'item' => $oneType, 'fAddXref' => 1 ];
			if( !$contact->storeXref( $typeHash ) ) {
				$result['errors'][] = "Row $rowNum: could not add type $oneType to '$title'";
			}
		}
	}

	// --- Remaining xref items ---
	contactCsvUpsertXref( $contact, 'SCREF', $scref );
	contactCsvUpsertXrefList( $contact, '#P', $phones );
	contactCsvUpsertXref( $contact, '#C',    $postcode, $address );
	contactCsvUpsertXrefList( $contact, '#F', $faxes );
	contactCsvUpsertXrefList( $contact, '#W', $websites, true );
	contactCsvUpsertXrefList( $contact, '#E', $emails, true );
	contactCsvUpsertXref( $contact, 'ACCNO', $accno );
	contactCsvUpsertXref( $contact, 'VAT_NO', $vatNo );

	return $result;
}
