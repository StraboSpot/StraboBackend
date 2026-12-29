<?php
/**
 * File: RgPilot.php
 * Description: Who may start sharing StraboExperimental projects (a research
 *              group, or inviting collaborators to one project) while the
 *              feature is tried out on the live site. Everyone else sees no
 *              menu entry, no Collaborators option and no form, and the
 *              server refuses them (RgGroups::create, ExpCollab::invite).
 *
 *              Someone invited by a pilot account can answer and then use
 *              what they were invited to; that is how a pilot tests with a
 *              second account, without adding it here.
 *
 *              Launch for everyone: isOpen() returns true (one line). That
 *              opens research groups and sharing single StraboExperimental
 *              projects together, and nothing else.
 *
 *              StraboField projects in groups have a switch of their own,
 *              fieldIsOpen(): the released StraboField app cannot open shared
 *              projects yet. Until it can, only accounts on the website's
 *              StraboField collaboration list are offered them
 *              (RgField::mayAdd).
 *
 *              Dev is open through $sharing_open_to_all = true and
 *              $sharing_field_open_to_all = true in includes/config.inc.php;
 *              where they are missing (the live site) the lists count.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class RgPilot {

	/** Jason */
	const USERPKEYS = array(3);

	const REFUSAL = 'Sharing StraboExperimental projects is not available for your account yet.';

	public static function isOpen() {
		return isset($GLOBALS['sharing_open_to_all']) && $GLOBALS['sharing_open_to_all'] === true;
	}

	/** May everyone put StraboField projects in groups? Not opened by isOpen(). */
	public static function fieldIsOpen() {
		return isset($GLOBALS['sharing_field_open_to_all']) && $GLOBALS['sharing_field_open_to_all'] === true;
	}

	/** May this person start a group or invite collaborators? */
	public static function canStart($pkey) {
		return (int)$pkey > 0 && (self::isOpen() || in_array((int)$pkey, self::USERPKEYS, true));
	}
}
