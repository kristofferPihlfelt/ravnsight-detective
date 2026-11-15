<?php
/**
 * A named investigation playbook: it turns "what is wrong?" into a hypothesis,
 * evidence and an ordinal confidence, over the same rule model as the platform.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation;

defined( 'ABSPATH' ) || exit;

interface Playbook {

	/** Stable key used in URLs and exports, e.g. 'after_update'. */
	public function key();

	/** Human, translatable problem statement, e.g. "Something broke after an update". */
	public function label();

	/** Short helper line shown under the label on the picker. */
	public function description();

	/** Run the playbook over the loaded context and return a Report. */
	public function investigate( Context $context );

	/**
	 * A short reference for this problem type: what it usually stems from, and a
	 * checklist to work through. Shown regardless of whether evidence was found.
	 *
	 * @return array{causes: array<int, string>, checklist: array<int, string>}
	 */
	public function guide();
}
