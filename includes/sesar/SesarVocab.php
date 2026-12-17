<?php
/**
 * File: includes/sesar/SesarVocab.php
 * Description: SESAR controlled vocabularies (object types, material types)
 *              cached in strabosamples.sesar_vocab_cache. The vocab
 *              endpoints are public; the cache is refreshed when older than
 *              MAX_AGE and, when SESAR is unreachable, the stale copy is
 *              served rather than failing the mint form.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/SesarClient.php';

class SesarVocab
{
	const MAX_AGE = 604800;   // 7 days
	const OBJECT_TYPES = 'object-types';
	const MATERIAL_TYPES = 'material-types';

	private $db;
	private $client;

	public function __construct($db, SesarClient $client)
	{
		$this->db = $db;
		$this->client = $client;
	}

	/** Full vocab rows (id, label, hierarchical_label, ...). */
	public function terms($vocab)
	{
		$env = $this->client->environment();
		$row = $this->db->get_row_prepared(
			"SELECT data, extract(epoch FROM now() - fetched_at) AS age
			   FROM strabosamples.sesar_vocab_cache WHERE environment = $1 AND vocab = $2",
			array($env, $vocab)
		);
		$cached = ($row !== null) ? json_decode($row->data, true) : null;
		if (!self::usable($cached)) $cached = null;
		if ($cached !== null && (float)$row->age < self::MAX_AGE) {
			return $cached;
		}
		try {
			$terms = $this->client->vocab($vocab);
		} catch (SesarError $e) {
			if ($cached !== null) return $cached;   // stale beats nothing
			throw $e;
		}
		// SESAR answered without terms (maintenance page, changed envelope):
		// never cached, or every mint would fail until the cache aged out.
		if (!self::usable($terms)) return $cached !== null ? $cached : array();
		$this->db->prepare_query(
			"INSERT INTO strabosamples.sesar_vocab_cache (environment, vocab, data, fetched_at)
			 VALUES ($1, $2, $3::jsonb, now())
			 ON CONFLICT (environment, vocab) DO UPDATE SET data = EXCLUDED.data, fetched_at = now()",
			array($env, $vocab, json_encode(array_values($terms)))
		);
		return $terms;
	}

	/** A vocab list worth keeping: at least one term with a label. */
	private static function usable($terms)
	{
		if (!is_array($terms)) return false;
		foreach ($terms as $t) {
			if (is_array($t) && isset($t['label']) && trim((string)$t['label']) !== '') return true;
		}
		return false;
	}

	/** Plain labels (for SesarMapper suggestions and form validation). */
	public function labels($vocab)
	{
		$out = array();
		foreach ($this->terms($vocab) as $t) {
			if (is_array($t) && isset($t['label'])) $out[] = (string)$t['label'];
		}
		return $out;
	}

	/**
	 * Materials SESAR will accept as general_material_type (D2 picker +
	 * SesarMapper suggestions): [{label, synonyms[]}]. SESAR enforces
	 * for_registration: broad categories ("Rock", "Igneous rock") are
	 * refused, specific names ("Limestone") are accepted (sandbox 09-26).
	 * Synonyms come from alt_label ("dolostone, pure dolomitic ...").
	 */
	public function registrableMaterials()
	{
		$out = array();
		$seen = array();
		foreach ($this->terms(self::MATERIAL_TYPES) as $t) {
			if (!is_array($t) || !isset($t['label']) || empty($t['for_registration'])) continue;
			$label = (string)$t['label'];
			if (isset($seen[mb_strtolower($label)])) continue;
			$seen[mb_strtolower($label)] = true;
			$syn = array();
			if (!empty($t['alt_label']) && is_string($t['alt_label'])) {
				foreach (explode(',', $t['alt_label']) as $a) {
					if (trim($a) !== '') $syn[] = trim($a);
				}
			}
			$out[] = array('label' => $label, 'synonyms' => $syn);
		}
		usort($out, function ($a, $b) { return strcasecmp($a['label'], $b['label']); });
		return $out;
	}

	/**
	 * SESAR's material tree for SesarMapper::materialsFit: every label =>
	 * the labels directly under it, all in lower case.
	 *
	 * @param bool $ask false = use the stored copy whatever its age and never
	 *                  call SESAR (page loads); empty when there is none
	 */
	public function materialChildren($ask = true)
	{
		if ($ask) {
			try { $terms = $this->terms(self::MATERIAL_TYPES); } catch (SesarError $e) { $terms = array(); }
		} else {
			$data = $this->db->get_var_prepared("SELECT data FROM strabosamples.sesar_vocab_cache WHERE environment = $1 AND vocab = $2",
				array($this->client->environment(), self::MATERIAL_TYPES));
			$terms = $data !== null ? json_decode($data, true) : array();
		}
		$out = array();
		foreach ((is_array($terms) ? $terms : array()) as $t) {
			if (!is_array($t) || !isset($t['label'])) continue;
			$label = mb_strtolower(trim((string)$t['label']));
			if (!isset($out[$label])) $out[$label] = array();
			foreach ((isset($t['parent_material_types']) && is_array($t['parent_material_types']) ? $t['parent_material_types'] : array()) as $p) {
				if (is_string($p)) $out[mb_strtolower(trim($p))][] = $label;
			}
		}
		return $out;
	}

	/**
	 * Object types grouped for the D2 dropdown: [group label => [leaf labels]].
	 * Top-level terms with no children form their own group.
	 */
	public function objectTypeGroups()
	{
		$groups = array();
		foreach ($this->terms(self::OBJECT_TYPES) as $t) {
			if (!is_array($t) || !isset($t['label'])) continue;
			$path = isset($t['hierarchical_label']) ? (string)$t['hierarchical_label'] : (string)$t['label'];
			$parts = array_map('trim', explode('>', $path));
			$group = $parts[0];
			if (!isset($groups[$group])) $groups[$group] = array();
			if (count($parts) > 1) $groups[$group][] = (string)$t['label'];
		}
		foreach ($groups as $g => $leaves) {
			if (empty($leaves)) $groups[$g] = array($g);
		}
		return $groups;
	}
}
