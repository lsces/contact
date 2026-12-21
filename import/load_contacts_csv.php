<?php
/**
 * Load contacts from an uploaded CSV. Rows are matched on title: an existing contact is updated, otherwise one is
 * created. The uploaded file is kept in storage/contact/archive/ under its own (sanitised) name, as the health
 * loaders do. Column layout, and '|' for several values in one cell: import/ImportContactCSV.php.
 *
 * Clear first (delete the contacts named in the file, then load them again): add clear=y to the URL; it is not
 * offered on the form.
 *
 * @package contact
 */

namespace Bitweaver\Liberty;

use Bitweaver\KernelTools;

require_once '../../kernel/includes/setup_inc.php';

if( !$gBitSystem->isPackageActive( 'contact' ) ) {
	$gBitSystem->fatalError( 'Contact package not active' );
}
if( !$gBitUser->hasPermission( 'p_contact_admin' ) ) {
	$gBitSystem->fatalError( KernelTools::tra( 'Permission denied' ) );
}

require_once __DIR__ . '/ImportContactCSV.php';

$loaded = $updated = $skipped = $deleted = 0;
$errors = [];
$csvFile = '';

if( !empty( $_FILES['csv_file']['tmp_name'] ) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK ) {
	$gBitUser->verifyTicket();
	$csvFile = basename( (string)$_FILES['csv_file']['name'] );
	$handle  = fopen( $_FILES['csv_file']['tmp_name'], 'r' );
	if( $handle === false ) {
		$errors[] = 'Cannot open the uploaded file.';
	} else {
		$rows   = [];
		$rowNum = 0;
		while( ( $data = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
			$rowNum++;
			if( $rowNum === 1 ) continue; // skip header
			$rows[] = $data;
		}
		fclose( $handle );

		if( ( $_REQUEST['clear'] ?? '' ) === 'y' ) {
			foreach( $rows as $data ) {
				$title = trim( $data[0] ?? '' );
				if( empty( $title ) ) continue;
				$contentId = $gBitDb->getOne(
					"SELECT `content_id` FROM `" . BIT_DB_PREFIX . "liberty_content`
					 WHERE `content_type_guid` IN ('contactperson','contactbusiness') AND `title` = ?",
					[ $title ]
				);
				if( $contentId ) {
					$contact = new \Bitweaver\Contact\Contact( (int)$contentId );
					$contact->load();
					$contact->expunge();
					$deleted++;
				}
			}
		}

		foreach( $rows as $idx => $data ) {
			$result   = contactCsvImportRow( $data, $idx + 2 );
			$loaded  += $result['loaded'];
			$updated += $result['updated'];
			$skipped += $result['skipped'];
			$errors   = array_merge( $errors, $result['errors'] );
		}

		$safeName   = preg_replace( '/[^A-Za-z0-9 ()._-]/', '_', $csvFile );
		$archiveDir = CONTACT_IMPORT_PATH . 'archive/';
		if( !is_dir( $archiveDir ) ) {
			mkdir( $archiveDir, 0777, true );
		}
		if( !move_uploaded_file( $_FILES['csv_file']['tmp_name'], $archiveDir . $safeName ) ) {
			$errors[] = 'The file was loaded but could not be saved in the archive.';
		}
	}
}

$gBitSmarty->assign( 'uploadForm', true );
$gBitSmarty->assign( 'loaded',  $loaded );
$gBitSmarty->assign( 'updated', $updated );
$gBitSmarty->assign( 'skipped', $skipped );
$gBitSmarty->assign( 'deleted', $deleted );
$gBitSmarty->assign( 'errors',  $errors );
$gBitSmarty->assign( 'csvFile', $csvFile );

$gBitSystem->display( 'bitpackage:contact/import_contacts.tpl', KernelTools::tra( 'Import Contacts' ) );
