<?php
/**
 * File: includes/sesar/SesarCompareProgress.php
 * Description: What a user chose in "Compare with SESAR" but has not applied
 *              yet, saved while they choose (Claire + Christine, 12-23), so
 *              that they can leave and continue. One row per choice: two
 *              open pages do not wipe each other's.
 *
 *              Items (the browser writes them, assets/js/sesar_compare.js):
 *                at                where they were: {scope, ids|null, step}
 *                skip|<section>    a section skipped for now: true
 *                off|<sample>      a sample not to link: its IGSN
 *                add|<sample>      an IGSN to add to a sample without one
 *                pick|<IGSN>       the copy to link: {id, held}
 *                ch|<sample>|<field>  a difference: {v: o|t|l, ours, theirs}
 *              A ch with v = l ("Change neither") is kept after the run, and
 *              counts while both values are the ones it was made for.
 *
 *              Nothing here changes a sample or a SESAR record: the choices
 *              only fill in the page, and SesarCompare::apply() checks each
 *              one again.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/SesarClient.php';

class SesarCompareProgress
{
	/** Items per save ("Use StraboSpot for all" writes one per difference). */
	const MAX_ITEMS = 20000;

	const ITEM = '/^(at|skip\|[a-z]{1,20}|(off|add|pick)\|.{1,200}|ch\|.{1,200}\|[a-z]{1,20})$/su';

	private $db;
	private $env;

	public function __construct($db, $environment)
	{
		$this->db = $db;
		$this->env = (string)$environment;
	}

	/** @return array item => value */
	public function load($userpkey)
	{
		$rows = $this->db->get_results_prepared(
			"SELECT item, value::text AS value FROM strabosamples.sesar_compare_choices WHERE userpkey = $1 AND environment = $2",
			array((int)$userpkey, $this->env)
		);
		$out = array();
		foreach ((is_array($rows) ? $rows : array()) as $r) $out[(string)$r->item] = json_decode($r->value, true);
		return $out;
	}

	/** @return array|null where the user left off: {scope, ids, step, saved_at (ISO 8601)} */
	public function left($userpkey)
	{
		$r = $this->db->get_row_prepared(
			"SELECT value::text AS value, to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS saved_at
			   FROM strabosamples.sesar_compare_choices WHERE userpkey = $1 AND environment = $2 AND item = 'at'",
			array((int)$userpkey, $this->env)
		);
		$at = $r === null ? null : json_decode($r->value, true);
		return is_array($at) ? $at + array('saved_at' => $r->saved_at) : null;
	}

	/**
	 * @param array $set item => value; null forgets the item
	 * @throws SesarError 400 for an unknown item, 500 when nothing was saved
	 */
	public function save($userpkey, array $set)
	{
		if (count($set) > self::MAX_ITEMS) throw new SesarError(400, 'Too many choices at once.');
		$put = array();
		$drop = array();
		foreach ($set as $item => $value) {
			if (!preg_match(self::ITEM, (string)$item)) throw new SesarError(400, 'Unknown choice.');
			if ($value === null) $drop[] = (string)$item; else $put[(string)$item] = $value;
		}
		$ok = true;
		if (!empty($put)) {
			$ok = $this->db->prepare_query(
				"INSERT INTO strabosamples.sesar_compare_choices (userpkey, environment, item, value)
				 SELECT $1::integer, $2::text, e.key, e.value FROM jsonb_each($3::jsonb) e
				 ON CONFLICT (userpkey, environment, item) DO UPDATE SET value = EXCLUDED.value, updated_at = now()",
				array((int)$userpkey, $this->env, json_encode($put))
			) !== false;
		}
		if ($ok && !empty($drop)) {
			$ok = $this->db->prepare_query(
				"DELETE FROM strabosamples.sesar_compare_choices
				  WHERE userpkey = $1 AND environment = $2 AND item IN (SELECT jsonb_array_elements_text($3::jsonb))",
				array((int)$userpkey, $this->env, json_encode($drop))
			) !== false;
		}
		if (!$ok) throw new SesarError(500, 'StraboSpot could not save your choices.');
	}

	/**
	 * One sample was applied: its choices are used up. "Change neither" stays.
	 * @param bool $all false = a value was left alone, so keep the choices of
	 *   values too (they count only while both sides are as they were)
	 */
	public function applied($userpkey, $sampleId, $igsn, $all)
	{
		$pre = 'ch|' . $sampleId . '|';
		$this->db->prepare_query(
			"DELETE FROM strabosamples.sesar_compare_choices
			  WHERE userpkey = $1 AND environment = $2
			    AND (item IN ('off|' || $3::text, 'add|' || $3::text, 'pick|' || upper($4::text))
			         OR ($5::boolean AND left(item, length($6::text)) = $6::text AND value->>'v' <> 'l'))",
			array((int)$userpkey, $this->env, (string)$sampleId, (string)$igsn, $all ? 't' : 'f', $pre)
		);
	}

	/** A run did everything: there is nothing to continue, and skipped sections are asked again next time. */
	public function finished($userpkey)
	{
		$this->db->prepare_query("DELETE FROM strabosamples.sesar_compare_choices WHERE userpkey = $1 AND environment = $2 AND (item = 'at' OR left(item, 5) = 'skip|')",
			array((int)$userpkey, $this->env));
	}

	/** Start over: forgets everything but the differences kept on purpose. */
	public function clear($userpkey)
	{
		$this->db->prepare_query(
			"DELETE FROM strabosamples.sesar_compare_choices
			  WHERE userpkey = $1 AND environment = $2 AND NOT (left(item, 3) = 'ch|' AND value->>'v' = 'l')",
			array((int)$userpkey, $this->env)
		);
	}
}
