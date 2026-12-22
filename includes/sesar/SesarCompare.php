<?php
/**
 * File: includes/sesar/SesarCompare.php
 * Description: "Compare with SESAR" (Claire Martin + Christine Regalla,
 *              12-15; decided by Jason 12-16): one guided run that links
 *              IGSNs, asks which copy of a sample is right, shows every
 *              difference side by side and updates either side.
 *
 *              scan()   reads only. The user's SESAR account (one list read;
 *                       its rows carry every compared field) against the
 *                       chosen samples and every other copy that holds one
 *                       of their IGSNs; IGSNs that are not in that list
 *                       (a team's, another person's) one by one, so that
 *                       SESAR says whether this account may edit them.
 *                       Samples without an IGSN get likely records of the
 *                       account, by name and location.
 *              apply()  one sample: link (moving the link from another copy
 *                       when asked), then the chosen values. SESAR is read
 *                       again; a value that is no longer what the user saw
 *                       is left alone and named in skipped[].
 *
 *              Nothing is decided here: the browser sends what the user
 *              chose. The writing is SesarPull (into the sample) and
 *              SesarPush (to SESAR), so their rules hold: owner only, never
 *              material, never clears a SESAR value, values of a
 *              StraboField sample that only the app may change stay.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/SesarPull.php';
require_once __DIR__ . '/SesarPush.php';

class SesarCompare
{
	/** Records farther away than this are not the same sample, whatever the name. */
	const FAR_M = 10000.0;

	/** Likely records shown per sample. */
	const OPTIONS = 3;

	const LOOKUP_CHUNK = 25;

	const LABELS = array(
		'name'        => 'Name',
		'description' => 'Description',
		'location'    => 'Location',
		'purpose'     => 'Purpose',
		'material'    => 'Material',
		'date'        => 'Collection date',
		'parent'      => 'Parent sample',
	);

	/** Compared field => SesarPull field (into the sample). */
	const PULL_FIELD = array('name' => 'name', 'description' => 'description', 'location' => 'location',
		'purpose' => 'display_sample_purpose', 'material' => 'display_sample_type');

	/** Compared field => SesarMapper::PUSH_FIELDS (to SESAR). Material is never sent. */
	const PUSH_FIELD = array(
		'name'        => array('name'),
		'description' => array('sample_description'),
		'location'    => array('latitude', 'longitude', 'latitude_end', 'longitude_end'),
		'purpose'     => array('purpose'),
		'date'        => array('sampling_start_date', 'sampling_date_precision'),
		'parent'      => array('parent_sample'),
	);

	private $db;
	private $client;
	private $conn;
	private $views;
	private $mint;
	private $pull;
	private $push;
	private $vocab;
	private $holders = null;     // storedDiffs(): one user per request
	private $materials = null;   // SESAR's material tree, read once per request
	private $env;

	public function __construct($db, SesarClient $client, SesarConnection $conn, SesarSampleView $views, SesarMint $mint, SesarPull $pull, SesarPush $push)
	{
		$this->db = $db;
		$this->client = $client;
		$this->conn = $conn;
		$this->views = $views;
		$this->mint = $mint;
		$this->pull = $pull;
		$this->push = $push;
		$this->vocab = new SesarVocab($db, $client);
		$this->env = $client->environment();
	}

	// =======================================================================
	// Scan
	// =======================================================================

	/**
	 * @param string[] $ids the chosen samples (others than the user's own are ignored)
	 * @return array {environment, truncated,
	 *   rows[] {sample_id, igsn, at: own|other|private|gone|missing|unknown,
	 *           (own: this account may edit the record, also a team's; other:
	 *           it may not), owner|null (only for a record that is not in the
	 *           account's personal list),
	 *           linked, minted, busy, link_back, sesar_name, diffs[]},
	 *   likely[] {sample_id, options[] {igsn, name, location, distance_m, same_name, diffs[]}}}
	 *   rows hold the chosen samples that have an IGSN plus every other copy
	 *   holding one of those IGSNs.
	 */
	public function scan($userpkey, array $ids)
	{
		$userpkey = (int)$userpkey;
		$want = array_fill_keys(array_map('strval', $ids), true);
		$samples = $this->samples($userpkey);
		$acct = $this->pull->accountSamples($userpkey);
		$records = array();
		foreach ($acct['rows'] as $r) $records[strtoupper((string)$r['igsn'])] = $r;

		$byIgsn = array();
		$held = array();
		$bare = array();
		foreach ($samples as $s) {
			if ($s['key'] !== null) {
				$held[$s['key']] = true;
				$byIgsn[$s['key']][] = $s;
			} elseif (isset($want[$s['id']])) {
				$bare[] = $s;
			}
		}
		$groups = array();
		foreach ($byIgsn as $k => $list) {
			foreach ($list as $s) {
				if (isset($want[$s['id']])) { $groups[$k] = $list; break; }
			}
		}

		$elsewhere = $this->lookup($userpkey, array_diff_key($groups, $records));
		$holders = $this->pull->holdersFor($userpkey);
		$rows = array();
		foreach ($groups as $k => $list) {
			if (isset($records[$k])) {
				$at = 'own';
				$rec = $records[$k];
			} else {
				$at = $elsewhere[$k]['at'];
				$rec = $elsewhere[$k]['record'];
			}
			foreach ($list as $s) {
				$busy = $s['reg_state'] === 'minting' || $s['reg_state'] === 'deactivation_requested';
				$diffs = array();
				if (is_array($rec) && !$busy) {
					$v = $this->views->build($s['id'], $userpkey, true);
					if ($v !== null) $diffs = $this->diffs($userpkey, $v, $rec, $at === 'own', $holders);
				}
				$rows[] = array(
					'sample_id'  => $s['id'],
					'igsn'       => $s['igsn'],
					'at'         => $at,
					'owner'      => isset($records[$k]) || !is_array($rec) ? null : SesarPull::ownerName($rec),
					'linked'     => $s['reg_state'] !== null,
					'minted'     => $s['reg_origin'] === 'minted',
					'busy'       => $busy,
					'link_back'  => $s['link_back'],
					'sesar_name' => is_array($rec) && isset($rec['name']) ? (string)$rec['name'] : '',
					'diffs'      => $diffs,
				);
			}
		}
		$likely = self::likely($bare, array_diff_key($records, $held));
		foreach ($likely as &$l) {
			$v = $this->views->build($l['sample_id'], $userpkey, true);
			foreach ($l['options'] as &$opt) {
				$opt['diffs'] = $v === null ? array() : $this->diffs($userpkey, $v, $records[strtoupper($opt['igsn'])], true, $holders);
			}
			unset($opt);
		}
		unset($l);
		return array(
			'environment' => $this->env,
			'truncated'   => $acct['truncated'],
			'rows'        => $rows,
			'likely'      => $likely,
		);
	}

	/**
	 * Labels of what differs between a linked sample and its SESAR record as
	 * last read (the list's "Differs from SESAR"). The same rules as scan(),
	 * so both name the same fields. Never calls SESAR.
	 * @param array $v SesarSampleView::build()  @param array $snapshot the stored record
	 */
	public function storedDiffs($userpkey, array $v, array $snapshot, $canEdit)
	{
		if ($this->materials === null) $this->materials = $this->vocab->materialChildren(false);
		if ($this->holders === null) $this->holders = $this->pull->holdersFor((int)$userpkey);
		return array_column($this->diffs((int)$userpkey, $v, $snapshot, $canEdit, $this->holders), 'label');
	}

	/** The user's samples with the IGSN that counts: their link's, else the one in the IGSN field. */
	private function samples($userpkey)
	{
		$rows = $this->db->get_results_prepared(
			"SELECT s.id, s.name, s.igsn, s.latitude, s.longitude,
			        r.igsn AS reg_igsn, r.state AS reg_state, r.origin AS reg_origin, r.related_resource_id AS rr
			   FROM strabosamples.samples s
			   LEFT JOIN strabosamples.sesar_registrations r
			          ON r.sample_id = s.id AND r.sample_userpkey = s.userpkey AND r.environment = $2 AND r.active
			  WHERE s.userpkey = $1 ORDER BY s.id",
			array((int)$userpkey, $this->env)
		);
		$out = array();
		foreach ((is_array($rows) ? $rows : array()) as $r) {
			$igsn = $r->reg_igsn !== null ? (string)$r->reg_igsn : SesarMapper::classifyIgsn($r->igsn)['normalized'];
			$out[] = array(
				'id'         => (string)$r->id,
				'name'       => trim((string)$r->name),
				'lat'        => is_numeric($r->latitude) ? (float)$r->latitude : null,
				'lon'        => is_numeric($r->longitude) ? (float)$r->longitude : null,
				'igsn'       => $igsn,
				'key'        => $igsn === null ? null : strtoupper($igsn),
				'reg_state'  => $r->reg_state,
				'reg_origin' => $r->reg_origin,
				'link_back'  => $r->rr !== null,
			);
		}
		return $out;
	}

	/**
	 * IGSNs that are not in the account's personal list. That list leaves out
	 * the records of the user's SESAR teams (Claire, 12-22), so each record is
	 * read signed in and its can_edit decides, as in SesarPull::fetch(). What
	 * SESAR does not show this account is asked in public once more, which
	 * tells a private record from an IGSN that does not exist.
	 */
	private function lookup($userpkey, array $groups)
	{
		static $AT = array('private' => 'private', 'gone' => 'gone', 'not_found' => 'missing');
		$igsns = array();
		foreach ($groups as $k => $list) $igsns[$k] = $list[0]['igsn'];
		$out = array();
		foreach (array_chunk($igsns, self::LOOKUP_CHUNK, true) as $chunk) {
			$client = $this->client;
			$ans = $this->conn->withAccess($userpkey, function ($access) use ($client, $chunk) { return $client->getSamples($access, array_values($chunk)); });
			$hidden = array_values(array_filter($chunk, function ($igsn) use ($ans) { return !isset($ans[$igsn]) || $ans[$igsn]['status'] === 'not_found'; }));
			$public = $client->lookupIgsns($hidden);
			foreach ($chunk as $k => $igsn) {
				$st = isset($ans[$igsn]) ? $ans[$igsn]['status'] : 'error';
				if ($st === 'found' && !empty($ans[$igsn]['record'])) {
					$rec = self::flat($ans[$igsn]['record']);
					$out[$k] = array('at' => SesarPull::mayEdit($rec) ? 'own' : 'other', 'record' => $rec);
					continue;
				}
				if (isset($public[$igsn])) $st = $public[$igsn]['status'];
				$out[$k] = array('at' => isset($AT[$st]) ? $AT[$st] : 'unknown', 'record' => null);
			}
		}
		return $out;
	}

	/** Some SESAR answers wrap values ({id, label, ...}) that the others give as text. */
	private static function flat(array $rec)
	{
		foreach (array('general_material_type' => 'label', 'parent_sample' => 'igsn') as $k => $in) {
			if (isset($rec[$k]) && is_array($rec[$k])) $rec[$k] = isset($rec[$k][$in]) ? $rec[$k][$in] : null;
		}
		return $rec;
	}

	// =======================================================================
	// Samples that may be registered already
	// =======================================================================

	/**
	 * Records of the account that look like a sample without an IGSN: the
	 * same name, or one that differs only in case, separators or leading
	 * zeros ("CR24-21b", "CR24-021B"), and not far apart. When either side
	 * has no location the name must be the same and say something ("1" does
	 * not). Nearest first.
	 * @return array[] {sample_id, options[]}
	 */
	public static function likely(array $samples, array $records)
	{
		$byName = array();
		foreach ($records as $r) {
			$k = self::nameKey(isset($r['name']) ? $r['name'] : '');
			if ($k !== '') $byName[$k][] = $r;
		}
		$out = array();
		foreach ($samples as $s) {
			$k = self::nameKey($s['name']);
			if ($k === '' || !isset($byName[$k])) continue;
			$opts = array();
			foreach ($byName[$k] as $r) {
				$lat = isset($r['latitude']) && is_numeric($r['latitude']) ? (float)$r['latitude'] : null;
				$lon = isset($r['longitude']) && is_numeric($r['longitude']) ? (float)$r['longitude'] : null;
				$same = mb_strtolower(trim((string)$r['name'])) === mb_strtolower($s['name']);
				$dist = ($s['lat'] !== null && $s['lon'] !== null && $lat !== null && $lon !== null)
					? SesarMapper::distanceM($s['lat'], $s['lon'], $lat, $lon) : null;
				if ($dist === null ? (!$same || mb_strlen($s['name']) < 4) : $dist > self::FAR_M) continue;
				$opts[] = array(
					'igsn'       => (string)$r['igsn'],
					'name'       => (string)$r['name'],
					'location'   => $lat !== null && $lon !== null ? self::place($lat, $lon) : null,
					'distance_m' => $dist === null ? null : (int)round($dist),
					'same_name'  => $same,
				);
			}
			if (empty($opts)) continue;
			usort($opts, function ($a, $b) {
				if ($a['same_name'] !== $b['same_name']) return $a['same_name'] ? -1 : 1;
				return ($a['distance_m'] === null ? PHP_INT_MAX : $a['distance_m']) <=> ($b['distance_m'] === null ? PHP_INT_MAX : $b['distance_m']);
			});
			$out[] = array('sample_id' => $s['id'], 'options' => array_slice($opts, 0, self::OPTIONS));
		}
		return $out;
	}

	/** "CR24-021B" -> "cr 24 21 b": runs of letters and of digits, leading zeros dropped. */
	public static function nameKey($name)
	{
		preg_match_all('/\p{L}+|\p{N}+/u', mb_strtolower((string)$name), $m);
		return implode(' ', array_map(function ($t) { return ctype_digit($t) ? (ltrim($t, '0') === '' ? '0' : ltrim($t, '0')) : $t; }, $m[0]));
	}

	// =======================================================================
	// Differences
	// =======================================================================

	/**
	 * What StraboSpot and the SESAR record say differently.
	 * @return array[] {field, label, ours|null, theirs|null, can: any of "o"
	 *   (ours can go to SESAR) and "t" (theirs can go into the sample), note|null}
	 */
	private function diffs($userpkey, array $v, array $rec, $canEdit, array $holders)
	{
		$owner = SesarPull::ownerName($rec);
		if ($this->materials === null) $this->materials = $this->vocab->materialChildren(true);
		$v['parent_igsn'] = $this->mint->registeredParentIgsn($v);
		$ours = SesarMapper::ownedFields($v);
		$patch = SesarMapper::pushPatch($ours, $rec);
		$field = !empty($v['field_linked']);
		$sent = function ($f) use ($patch) { return (bool)array_intersect(self::PUSH_FIELD[$f], array_keys($patch)); };
		// Some SESAR records hold the word "undefined" where an app had no value (real ones, 12-16): empty.
		$text = function ($a, $k) { $t = isset($a[$k]) && !is_array($a[$k]) ? trim((string)$a[$k]) : ''; return $t === '' || $t === 'undefined' ? null : $t; };
		$out = array();
		$add = function ($f, $o, $t, $can, $note = null) use (&$out, $canEdit, $owner) {
			if (!$canEdit) {
				$can = str_replace('o', '', $can);
				if ($o !== null && $t === null) return;   // nothing to take, nothing may be sent
				$note = ($owner === null ? 'Another SESAR account' : $owner) . ' owns this record at SESAR and your account cannot edit it, so StraboSpot cannot change it.' . ($can === '' ? '' : ' You can copy its value here.');
			}
			$out[] = array('field' => $f, 'label' => self::LABELS[$f], 'ours' => $o, 'theirs' => $t, 'can' => $can, 'note' => $note);
		};

		foreach (array('name' => 'name', 'description' => 'sample_description') as $f => $k) {
			$o = $text($ours, $k);
			$t = $text($rec, $k);
			if ($o !== $t) $add($f, $o, $t, ($o === null ? '' : 'o') . ($t === null ? '' : 't'));
		}

		$lat = isset($rec['latitude']) && is_numeric($rec['latitude']) ? (float)$rec['latitude'] : null;
		$lon = isset($rec['longitude']) && is_numeric($rec['longitude']) ? (float)$rec['longitude'] : null;
		$theirs = $lat === null || $lon === null ? null : self::place($lat, $lon,
			isset($rec['latitude_end']) ? $rec['latitude_end'] : null, isset($rec['longitude_end']) ? $rec['longitude_end'] : null);
		$has = $ours['latitude'] !== null && $ours['longitude'] !== null;
		if ($has && $sent('location')) {
			$add('location', self::place($ours['latitude'], $ours['longitude'],
					isset($ours['latitude_end']) ? $ours['latitude_end'] : null, isset($ours['longitude_end']) ? $ours['longitude_end'] : null),
				$theirs, $field || $theirs === null ? 'o' : 'ot',
				$field && $theirs !== null ? 'This sample comes from StraboField, where only the app can change its location. You can send it to SESAR or leave both as they are.' : null);
		} elseif (!$has && $theirs !== null) {
			$add('location', null, $theirs, $field ? '' : 't',
				$field ? 'This sample comes from StraboField, where only the app can give it a location.' : null);
		}

		$o = $text($ours, 'purpose');
		$t = $text($rec, 'purpose');
		if ($field) {   // an empty Field value contradicts nothing
			if ($o !== null && $sent('purpose')) {
				$add('purpose', $o, $t, 'o', $t === null ? null
					: 'This sample comes from StraboField. To keep SESAR\'s purpose, change it with Edit on the sample\'s page or in the app.');
			}
		} elseif ($o !== $t) {
			$add('purpose', $o, $t, ($o === null ? '' : 'o') . ($t === null ? '' : 't'));
		}

		foreach (SesarMapper::pullProposals($v, $rec, $this->materials) as $p) {
			if ($p['field'] !== 'display_sample_type' || in_array($p['action'], array('same', 'agree'), true)) continue;
			$add('material', $p['current'] === null ? null : (string)$p['current'], trim((string)$p['sesar']), $p['action'] === 'flag' ? '' : 't',
				$p['action'] === 'flag' ? 'Material is never sent from here. Change it on the sample\'s page, or at SESAR, whichever is wrong.'
					: ($p['action'] === 'overwrite' ? 'Material is never sent from here. To keep yours, change it at SESAR.' : null));
		}

		if ($sent('date')) {
			$day = function ($a) use ($text) {
				$d = $text($a, 'sampling_start_date');
				if ($d === null) return null;
				$ts = strtotime($d);
				$p = $text($a, 'sampling_date_precision');
				return ($ts === false ? $d : gmdate('Y-m-d H:i', $ts) . ' UTC') . ($p === null || $p === 'time' ? '' : ' (' . $p . ' only)');
			};
			$add('date', $day($ours), $day($rec), 'o');
		}

		$t = SesarMapper::classifyIgsn(isset($rec['parent_sample']) ? $rec['parent_sample'] : '')['normalized'];
		$o = isset($ours['parent_sample']) ? (string)$ours['parent_sample'] : null;
		$h = $t !== null && isset($holders[strtoupper($t)]) && $holders[strtoupper($t)]['id'] !== $v['id'] ? $holders[strtoupper($t)] : null;
		$isParent = $h !== null && $v['parent_sample_id'] !== null && (string)$v['parent_sample_id'] === $h['id'] && (int)$v['parent_userpkey'] === $userpkey;
		if (!$isParent && strcasecmp((string)$o, (string)$t) !== 0 && ($o !== null || $h !== null)) {
			$name = $v['parent_sample_id'] === null ? null : (string)$this->db->get_var_prepared(
				"SELECT COALESCE(NULLIF(btrim(name), ''), id) FROM strabosamples.samples WHERE id = $1 AND userpkey = $2",
				array((string)$v['parent_sample_id'], (int)$v['parent_userpkey']));
			$add('parent', $name === null ? null : $name . ($o === null ? ' (no IGSN)' : ' (' . $o . ')'),
				$t === null ? null : ($h === null ? $t : $h['name'] . ' (' . $t . ')'),
				($o === null ? '' : 'o') . ($h === null ? '' : 't'));
		}
		return $out;
	}

	/** "lat, lon", plus " to lat, lon" for a line. */
	private static function place($lat, $lon, $lat2 = null, $lon2 = null)
	{
		$n = function ($x) { return rtrim(rtrim(number_format((float)$x, 6, '.', ''), '0'), '.'); };
		return $n($lat) . ', ' . $n($lon) . (is_numeric($lat2) && is_numeric($lon2) ? ' to ' . $n($lat2) . ', ' . $n($lon2) : '');
	}

	// =======================================================================
	// Apply (one sample)
	// =======================================================================

	/**
	 * @param array $in igsn; move_from (sample id whose link moves here, or
	 *   ''); add (bool: the sample has no IGSN yet, write this one into it);
	 *   choices {field: {side: o|t, ours, theirs}} with the values shown
	 * @return array {ok, igsn, landing_url, environment, access, linked, moved,
	 *   added, sent[], copied[], link_back_added, skipped[] {field, why}, notes[]}
	 */
	public function apply($userpkey, $sampleId, array $in)
	{
		$userpkey = (int)$userpkey;
		$sampleId = (string)$sampleId;
		$cls = SesarMapper::classifyIgsn(isset($in['igsn']) ? $in['igsn'] : '');
		if ($cls['normalized'] === null) throw new SesarError(400, 'That is not an IGSN.');
		$igsn = $cls['normalized'];
		$from = isset($in['move_from']) ? (string)$in['move_from'] : '';
		$choices = isset($in['choices']) && is_array($in['choices']) ? $in['choices'] : array();

		$v = $this->views->build($sampleId, $userpkey, true);
		if ($v === null) throw new SesarError(404, 'This is not one of your samples.');
		$holder = $this->db->get_row_prepared(
			"SELECT sample_id, origin FROM strabosamples.sesar_registrations
			  WHERE sample_userpkey = $1 AND environment = $2 AND active AND upper(igsn) = upper($3) AND sample_id <> $4 LIMIT 1",
			array($userpkey, $this->env, $igsn, $sampleId)
		);
		if ($holder !== null && (string)$holder->sample_id !== $from) {
			throw new SesarError(409, $igsn . ' is linked to another of your samples now. Please compare again.');
		}
		if ($holder !== null && $holder->origin !== 'linked') {
			throw new SesarError(409, $igsn . ' was registered from another copy of this sample, so its link cannot be moved.');
		}

		$reg = $this->db->get_row_prepared(
			"SELECT igsn, state FROM strabosamples.sesar_registrations
			  WHERE sample_id = $1 AND sample_userpkey = $2 AND environment = $3 AND active",
			array($sampleId, $userpkey, $this->env)
		);
		$stored = SesarMapper::classifyIgsn($v['igsn'])['normalized'];
		$add = false;
		if ($reg !== null) {
			if (strcasecmp((string)$reg->igsn, $igsn) !== 0) throw new SesarError(409, 'This sample is linked to ' . $reg->igsn . ' now. Please compare again.');
			if ($reg->state !== 'active') throw new SesarError(409, 'Another SESAR action on this sample is not finished yet.');
		} elseif ($stored === null) {
			if (empty($in['add'])) throw new SesarError(409, 'This sample no longer holds ' . $igsn . '. Please compare again.');
			$add = true;
		} elseif (strcasecmp($stored, $igsn) !== 0) {
			throw new SesarError(409, 'This sample holds ' . $stored . ' now. Please compare again.');
		}

		// One SESAR read serves every step below (SesarPull::reuse).
		$f = $this->pull->fetch($userpkey, $igsn);
		$igsn = (string)$f['record']['igsn'];
		$holders = $this->pull->holdersFor($userpkey);
		if ($add) {
			if (!$f['can_edit']) throw new SesarError(403, $igsn . ' is not in your SESAR account.');
			if (isset($holders[strtoupper($igsn)])) throw new SesarError(409, $igsn . ' is in your sample "' . $holders[strtoupper($igsn)]['name'] . '" now. Please compare again.');
		}

		$now = array();
		foreach ($this->diffs($userpkey, $v, $f['record'], $f['can_edit'], $holders) as $d) $now[$d['field']] = $d;
		$side = array('o' => array(), 't' => array());
		$skipped = array();
		foreach ($choices as $field => $c) {
			if (!isset(self::LABELS[$field]) || !is_array($c) || !isset($c['side']) || !isset($side[$c['side']])) continue;
			if (!isset($now[$field])) continue;   // the same on both sides by now
			$d = $now[$field];
			if (!array_key_exists('ours', $c) || !array_key_exists('theirs', $c) || $c['ours'] !== $d['ours'] || $c['theirs'] !== $d['theirs']) {
				$skipped[] = array('field' => $d['label'], 'why' => 'It changed since you looked, so it was left alone. Compare again to see it.');
			} elseif (strpos($d['can'], $c['side']) === false) {
				$skipped[] = array('field' => $d['label'], 'why' => 'It cannot be changed on that side.');
			} else {
				$side[$c['side']][] = $field;
			}
		}

		if ($add) $this->pull->setIgsn($userpkey, $sampleId, $igsn);
		if ($holder !== null) $this->pull->unlink($userpkey, $from);

		$this->pull->reuse($f);
		try {
			$seen = array();
			foreach ($side['t'] as $field) {
				if (isset(self::PULL_FIELD[$field])) $seen[self::PULL_FIELD[$field]] = self::pullValue($field, $f['record']);
			}
			try {
				$p = $this->pull->apply($userpkey, $sampleId, array('mode' => 'compare', 'accept' => array_keys($seen), 'seen' => $seen,
					'parent' => in_array('parent', $side['t'], true)));
			} catch (SesarError $e) {
				if ($holder !== null) $this->giveBack($userpkey, $from, $igsn);
				throw $e;
			}
			$notes = $p['notes'];
			foreach ($p['skipped'] as $k) $skipped[] = array('field' => SesarPull::LABELS[$k['field']], 'why' => $k['why']);
			$copied = array_map(function ($x) { return SesarPull::LABELS[$x]; }, $p['applied']);
			if ($p['parent_set']) $copied[] = self::LABELS['parent'];

			$sent = array();
			$back = false;
			if ($p['access'] === 'managed') {
				$only = array();
				foreach ($side['o'] as $field) $only = array_merge($only, self::PUSH_FIELD[$field]);
				try {
					$r = $this->push->apply($userpkey, $sampleId, array('mode' => 'bulk', 'only' => $only));
					$sent = $r['sent'];
					$back = $r['link_back_added'];
					$notes = array_merge($notes, $r['notes']);
				} catch (SesarError $e) {
					// Linked and updated here already: say so instead of a bare failure.
					$notes[] = 'SESAR was not updated: ' . $e->getMessage();
					foreach ($side['o'] as $field) $skipped[] = array('field' => self::LABELS[$field], 'why' => 'Not sent to SESAR.');
				}
			}
		} finally {
			$this->pull->reuse(null);
		}
		return array(
			'ok'              => true,
			'igsn'            => $igsn,
			'landing_url'     => SesarAccess::landingUrl($igsn, $this->env),
			'environment'     => $this->env,
			'access'          => $p['access'],
			'linked'          => $reg === null,
			'moved'           => $holder !== null,
			'added'           => $add,
			'sent'            => $sent,
			'copied'          => $copied,
			'link_back_added' => $back,
			'skipped'         => $skipped,
			'notes'           => $notes,
		);
	}

	/** The link could not be made on the new copy: put it back on the old one. */
	private function giveBack($userpkey, $sampleId, $igsn)
	{
		try {
			$this->pull->apply($userpkey, $sampleId, array('mode' => 'review', 'accept' => array()));
		} catch (SesarError $e) {
			throw new SesarError($e->status, $igsn . ' was unlinked from its old copy, but could not be linked to the new one or back ('
				. $e->getMessage() . '). Nothing is lost: compare again to link it.', $e->errors);
		}
	}

	/** What SesarPull::apply expects back as "the value the user saw". */
	private static function pullValue($field, array $rec)
	{
		static $KEY = array('name' => 'name', 'description' => 'sample_description', 'purpose' => 'purpose', 'material' => 'general_material_type');
		if ($field === 'location') return array((float)$rec['latitude'], (float)$rec['longitude']);
		return isset($rec[$KEY[$field]]) ? $rec[$KEY[$field]] : null;
	}
}
