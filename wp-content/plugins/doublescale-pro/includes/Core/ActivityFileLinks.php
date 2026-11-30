<?php
/**
 * Download links on file activities, signed again when a timeline is read.
 *
 * A "file attached" activity stores the download link from the moment the
 * file was attached, and a signed link only works for an hour or two, so the
 * project, deal and task timelines showed a link that answered "Invalid or
 * expired download link". Free's contact timeline already signs it again on
 * every read ({@see \DoubleScale\Modules\Activities\Services\FileActivityPresenter});
 * these timelines do the same here.
 *
 * Only the file the activity itself names (`attachment_id`, written by the
 * server when the file was attached) is signed, and only while that file
 * still exists; a removed file loses its link. The timelines that call this
 * have already checked that the reader may see the record.
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Core;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Models\AttachmentModel;
use DoubleScale\Core\Services\AttachmentService;

/**
 * ActivityFileLinks class.
 */
final class ActivityFileLinks {

	/**
	 * Activity data with a fresh download link, or none once the file is gone.
	 *
	 * Data without an `attachment_id` (every non-file activity) comes back as it is.
	 *
	 * @param mixed $data Activity data.
	 * @return mixed
	 */
	public static function refresh( $data ) {
		if ( ! is_array( $data ) || empty( $data['attachment_id'] ) || ! array_key_exists( 'url', $data ) ) {
			return $data;
		}

		$attachment = AttachmentModel::find( (int) $data['attachment_id'] );
		if ( $attachment instanceof AttachmentModel && 'active' === (string) $attachment->status ) {
			$data['url'] = ( new AttachmentService() )->signed_url( $attachment );
		} else {
			unset( $data['url'] );
		}

		return $data;
	}
}
