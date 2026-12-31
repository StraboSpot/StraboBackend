<?php
/**
 * File: strabospotclass.php
 * Description: StraboSpot class
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


class StraboSpot
{

	 public function __construct($neodb,$userpkey,$db){
		 $this->neodb=$neodb;
		 $this->userpkey=$userpkey;
		 $this->db=$db;
		 $this->testing = false;
	 }

	 public function setuserpkey($userpkey){
		 $this->userpkey=$userpkey;
	 }

	 public function getuserpkey(){
		 return $this->userpkey;
	 }

	 /**
	  * Inject project/dataset context for the strabosamples mirror hook
	  * inside insertSpot / deleteSingleSpot. Bulk controllers should call
	  * this before their spot loops so auto-seed collaborators and link
	  * metadata get populated on first write. Single-spot edit paths can
	  * skip it — insertSpot falls back to a Cypher lookup.
	  */
	 public function setSampleSyncContext($projectStraboId, $datasetStraboId){
		 $this->currentProjectStraboId = $projectStraboId !== null && $projectStraboId !== '' ? (string)$projectStraboId : null;
		 $this->currentDatasetStraboId = $datasetStraboId !== null && $datasetStraboId !== '' ? (string)$datasetStraboId : null;
	 }
	 public function clearSampleSyncContext(){
		 $this->currentProjectStraboId = null;
		 $this->currentDatasetStraboId = null;
	 }

	 /**
	  * Re-mirror a moved spot's samples under a new project/dataset context.
	  * The Neo4j Spot is unchanged by a move, but its owning dataset/project
	  * changed — so the strabosamples link metadata + auto-seed collaborators
	  * must be refreshed. Reads the spot from Neo4j and re-runs the sync hook
	  * with the new context (geometry/lat-lng preserved). Uses the currently
	  * set userpkey (effectiveOwner on the collaborator path).
	  */
	 public function resyncSpotSamples($spotid, $projectStraboId, $datasetStraboId){
		 require_once __DIR__ . '/lib/sample_sync.php';
		 return field_sample_sync_resync_spot(
			 $this->db, $this->neodb, $spotid, $this->userpkey,
			 $projectStraboId, $datasetStraboId
		 );
	 }

	 public function settesting($testing){
		 $this->testing=$testing;
	 }

	 public function setneohandler($neodb){
		 $this->neodb=$neodb;
	 }

	 public function setdbhandler($db){
		 $this->db=$db;
	 }

	 public function setuuid($uuid){
		 $this->uuid=$uuid;
	 }

	 public function setrowbuilder($rowbuilder){
		 $this->rowbuilder=$rowbuilder;
	 }

	public function logToFile($var,$label=null){
		if(is_writable("log.txt")){
			if($label==""){$label="LogToFile";}
			$out = print_r($var, true);
			file_put_contents ("log.txt", "\n\n$label\n$out \n", FILE_APPEND);
		}
	}

	public function dumpVar($var){
		echo "<pre>";
		print_r($var);
		echo "</pre>";
	}
	
	public function doTest(){
		echo $this->userpkey;
		exit();
	}

	function escape($json){ //escapes json to javascript notation for neo4j parameters
		if($this->isJson($json)){

			$delim="";
			$returnstring="";
			$json=json_decode($json,true);
			foreach($json as $key=>$value){
				if(is_string($value)){
					$value=addslashes($value);
				}

				if(is_bool($value)){
					$returnstring = $returnstring.$delim.$key.":".$value;
				}elseif(is_string($value)){
					$returnstring = $returnstring.$delim.$key.":"."\"".$value."\"";
				}else{
					$returnstring = $returnstring.$delim.$key.":".$value;
				}

				$delim=",";

		}

			return "{".$returnstring."}";

		}else{

			return $json;

		}

	}

	function isJson($string) {
		json_decode($string);
		return (json_last_error() == JSON_ERROR_NONE);
	}

	public function createId(){

		$time = time();
		$extra = rand(111,999);
		$id = (int) $time.$extra;
		return $id;
	}

	/**
	 * Serialize the check-then-create sections of insertSpot /
	 * insertDataset / insertProject across concurrent API requests.
	 *
	 * Neo4j has no uniqueness constraint on (id, userpkey) — two
	 * simultaneous uploads of the same entity (e.g. two collaborators
	 * syncing the same project at once) both miss the existence probe and
	 * both CREATE, leaving duplicate nodes. The duplicates then poison
	 * collaboration auth (getDatasetContext resolves an arbitrary copy, so
	 * collaborators draw spurious 403s) and double every export.
	 *
	 * A PostgreSQL advisory lock keyed on (entity class, id, userpkey)
	 * makes probe+create mutually exclusive. PG releases advisory locks
	 * automatically when the connection closes, so a fatal mid-request
	 * cannot leak the lock beyond that request's lifetime. Lock class
	 * 7501 namespaces these away from any other advisory-lock use.
	 * hashtext() collisions across distinct keys only cause harmless
	 * extra serialization, never missed mutual exclusion for the same key.
	 */
	// The same locks for a controller that has to compare and save as one step.
	// A lock is taken again by the insert methods on the same connection, which
	// PostgreSQL counts, so each lock needs its own unlock.
	public function lockUpload($kind, $id, $userpkey){
		$this->lockUploadKey($kind . ":" . (int)$id . ":" . (int)$userpkey);
	}

	public function unlockUpload($kind, $id, $userpkey){
		$this->unlockUploadKey($kind . ":" . (int)$id . ":" . (int)$userpkey);
	}

	private function lockUploadKey($key){
		$this->db->prepare_query("SELECT pg_advisory_lock(7501, hashtext($1))", array($key));
	}

	private function unlockUploadKey($key){
		$this->db->prepare_query("SELECT pg_advisory_unlock(7501, hashtext($1))", array($key));
	}

	/**
	 * Spot, dataset, project and image ids go into Cypher as numbers. Anything that is not a whole
	 * number becomes -1, an id no node has, so the caller sees "not found".
	 */
	private function nodeId($id){
		if(is_int($id)) return $id;
		if(is_float($id)) $id = sprintf('%.0f', $id);
		$id = is_scalar($id) ? trim((string)$id) : '';
		return preg_match('/^-?[0-9]{1,18}\z/', $id) ? (int)$id : -1;
	}

	public function getSingleSpot($feature_id){
		$feature_id = $this->nodeId($feature_id);

		$querystring="MATCH (s:Spot {id:$feature_id,userpkey:$this->userpkey}) optional match (s)-[b:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";

		$records = $this->neodb->get_results($querystring);

		$count=count($records);

		if($count > 0){

			$record = $records[0];
			$data = $this->singleSpotJSON($record);

		}else{
			//Error, sample not found
			$data = new StdClass();
			$data->Error = "Feature $feature_id not found.";
		}

		return $data;

	}

	public function getPublicSingleSpot($feature_id){

		// Only a spot in a dataset the viewer may read (public project, own, or accepted collaborator),
		// pinned to its owner since spot ids are not unique across accounts (2026-10-21, see
		// permittedDatasetsByOwner); anything else is "not found".
		$feature_id = (int)$feature_id;
		$dsids = array();
		foreach($this->neodb->query("MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot {id:$feature_id}) WHERE d.userpkey = s.userpkey RETURN d.id AS dsid") as $record){
			$dsids[] = (int)$record->get('dsid');
		}
		$spotstring = "false";
		foreach($this->permittedDatasetsByOwner(implode(",", $dsids)) as $owner => $list){
			$spotstring = "s.userpkey=".(int)$owner;
			break;
		}

		$querystring="MATCH (s:Spot {id:$feature_id}) where $spotstring optional match (s)-[b:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";

		$records = $this->neodb->get_results($querystring);

		$count=count($records);

		if($count > 0){

			$record = $records[0];
			$data = $this->singleSpotJSON($record);

		}else{
			//Error, sample not found
			$data = new StdClass();
			$data->Error = "Feature $feature_id not found.";
		}

		return $data;

	}

	public function findSpot($spot_id){
		$spot_id = $this->nodeId($spot_id);

		$querystring = "MATCH (n:Spot) WHERE (n.id = $spot_id) and n.userpkey = $this->userpkey RETURN id(n);";

		$spotid = $this->neodb->get_var($querystring);

		if($spotid != ""){
			return $spotid;
		}else{
			return false;
		}

	}

	public function findImage($image_id){
		$image_id = $this->nodeId($image_id);

		$querystring = "MATCH (n:Image) WHERE n.id = $image_id RETURN count(*);";

		$body = $this->neodb->query($querystring);

		$count = (int)$body->results[0]->data[0]->row[0];

		if($count > 0){
			return true;
		}else{
			return false;
		}

	}

	public function deleteSingleSpot($id,$newuserpkey=""){
		$id = $this->nodeId($id);

		if($newuserpkey != ""){
			$userpkey = $newuserpkey;
		}else{
			$userpkey = $this->userpkey;
		}

		// Mirror sample removal into strabosamples.* BEFORE the Neo4j delete
		// so we can still read json_samples + isSample (samples/field-integration).
		require_once __DIR__ . '/lib/sample_sync.php';
		field_sample_sync_remove_spot($this->db, $this->neodb, $id, $userpkey);

		// Delete the spot and what belongs to it alone (its measurements,
		// samples, traces and so on, at any depth). Three things below a spot
		// can belong to another spot too, and must not go with it:
		//   - another spot or a tag, reached through a leftover IS_RELATED_TO
		//     or IS_TAGGED link of older data (nothing creates these today);
		//   - a photo record that another spot still lists (one Image node per
		//     image id). Only its link to this spot goes.
		// The old query deleted everything reachable, so uploading one dataset
		// took a shared photo away from a spot in another dataset.
		// Test: tests/spotdelete/shared_nodes_test.php
		$this->neodb->query("MATCH (s:Spot {id: $id,userpkey:$userpkey})
			OPTIONAL MATCH p = (s)-[*1..]->(n)
			WHERE NONE(r IN relationships(p) WHERE type(r) IN ['IS_RELATED_TO','IS_TAGGED'])
			  AND NONE(x IN tail(nodes(p)) WHERE x:Spot OR x:Tag)
			WITH s, collect(DISTINCT n) AS below
			UNWIND (CASE WHEN size(below) = 0 THEN [null] ELSE below END) AS n
			OPTIONAL MATCH (o:Spot)-[:HAS_IMAGE]->(n) WHERE n:Image AND o <> s
			WITH s, n, count(o) AS otherspots
			WITH s, collect(CASE WHEN otherspots = 0 THEN n END) AS own
			FOREACH (x IN own | DETACH DELETE x)
			DETACH DELETE s");

		// StraboSearch live-sync (§5.3): drop the spot's item + image index
		// rows (post-delete — identity is denormalized in the index). NOT
		// suppressed during bulk uploads: server-only spots deleted mid-loop
		// must leave the index regardless.
		require_once __DIR__ . '/lib/search_sync.php';
		field_search_sync_remove_spot($this->db, $id, $userpkey);
		
		/*
		$this->neodb->query("match (sp:Spot {id:$id,userpkey:$this->userpkey})-[r:IS_RELATED_TO]-() delete r;");
		$this->neodb->query("match (sp:Spot {id:$id,userpkey:$this->userpkey})-[r:IS_TAGGED]->() delete r;");

		$this->neodb->query("match (sp:Spot {id:$id,userpkey:$this->userpkey})
							optional match (ds:Dataset)-[dsetr:HAS_SPOT]->(sp)
							optional match (spat)-[orrr:RTREE_REFERENCE]->(sp)
							optional match (sp)-[hir:HAS_IMAGE]->(img:Image)
							optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)
							optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)-[aor:HAS_ASSOCIATED_ORIENTATION]->(ao:Orientation)
							optional match (sp)-[rur:HAS_ROCK_UNIT]->(ru:RockUnit)
							optional match (sp)-[htr:HAS_TRACE]->(trace:Trace)
							optional match (sp)-[sr:HAS_SAMPLE]->(s:Sample)
							optional match (sp)-[ofr:HAS_OTHER_FEATURE]->(of:OtherFeature)
							optional match (sp)-[tdr:HAS_3D_STRUCTURE]->(td:_3DStructure)
							optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)
							optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)-[rr:HAS_RELATIONSHIP]->(r:Relationship)
							delete aor,ao,or,o,rur,ru,htr,trace,sr,s,ofr,of,tdr,td,rr,r,ir,i,hir,img,orrr,dsetr,sp");
		*/
	}

	public function getMySpots(){

		//get the features from neo4j
		$querystring = "MATCH (s:Spot) WHERE s.userpkey = $this->userpkey optional match (s)-[b:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";
		$json = $this->getFeatureCollection($querystring);
		return $json;

	}

	public function deleteMySpots(){

		//delete datasets
		

	}

	public function singleSpotJSON($record){

		$s = $record->get("s");
		$featuredata=$s->values();

		$imagedata = $record->get("i");

		$data = new StdClass();
		$data->properties = new StdClass();

		if(!empty($imagedata)){
			$imagecount=0;
			$imagestuff=array();
			foreach($imagedata as $thisimage){
				$imagestuff[$imagecount] = new StdClass();
				$id = $thisimage->values();
				foreach($id as $key=>$value){
					if($key!="userpkey" && $key!="origfilename" && $key!="filename" && $key!="imagesha1" ){
						$imagestuff[$imagecount]->$key=$value;
					}
				}
				if($id->annotated=="1"){
					$imagestuff[$imagecount]->annotated=true;
				}else{
					$imagestuff[$imagecount]->annotated=false;
				}
				$imagestuff[$imagecount]->self="https://strabospot.org/db/image/".$id["id"];
				$imagecount++;
			}

			$data->properties->images=$imagestuff;
		}

		$wkt=$featuredata["wkt"];

		$origwkt=$featuredata["origwkt"];
		$gtype=$featuredata["gtype"];
		$date=$featuredata["date"];

		$name=$featuredata["name"];

		$userpkey=$featuredata["userpkey"];
		$feature_id=$featuredata["id"];

		if($this->isarc){
			if($origwkt!=""){
				$mywkt = geoPHP::load($origwkt,"wkt");
				$newjson = $mywkt->out('json');
				$newjson = json_decode($newjson);
				$data->original_geometry=$newjson;
			}
			if($wkt!=""){
				$mywkt = geoPHP::load($wkt,"wkt");
				$newjson = $mywkt->out('json');
				$newjson = json_decode($newjson);
				$data->geometry=$newjson;
			}
		}else{
			if($wkt!=""){
				$mywkt = geoPHP::load($origwkt,"wkt");
				$newjson = $mywkt->out('json');
				$newjson = json_decode($newjson);
				$data->geometry=$newjson;
			}
		}

		foreach($featuredata as $key=>$value){

			if(	$key != "wkt" &&
				$key != "origwkt" &&
				$key != "gtype" &&
				$key != "bbox" &&
				$key != "userpkey"
				){

				$key=str_replace("json_","",$key);

				if(is_array(json_decode($value)) || is_object(json_decode($value))){

					$value=json_decode($value);

				}

				$data->properties->{$key}=$value;

			}

		}

		$data->type="Feature";
		$data->properties->self="https://strabospot.org/db/feature/$feature_id";

		return $data;

	}

	public function singleSpotJSONFromFeatureData($featuredata,$imagedata){

		if(!empty($imagedata)){
			$imagecount=0;
			$imagestuff=array();
			foreach($imagedata as $id){
				foreach($id as $key=>$value){
					if($this->testing){
						if($key!="userpkey" ){
							$imagestuff[$imagecount][$key]=$value;
						}
					}else{
						if($key!="userpkey" && $key!="origfilename" && $key!="filename" && $key!="imagesha1" ){
							$imagestuff[$imagecount][$key]=$value;
						}
					}
				}
				if($id->annotated=="1"){
					$imagestuff[$imagecount]['annotated']=true;
				}else{
					$imagestuff[$imagecount]['annotated']=false;
				}
				$imagestuff[$imagecount]['self']="https://strabospot.org/db/image/".$id->id;
				$imagecount++;
			}
			$data['properties']['images']=$imagestuff;
		}

		if($this->isarc){
			if($featuredata->origwkt!=""){
				$mywkt = geoPHP::load($featuredata->origwkt,"wkt");
				$newjson = $mywkt->out('json');
				$newjson = json_decode($newjson);
				$data['original_geometry']=$newjson;
				$wkt=$featuredata->wkt;
			}
		}else{
			$wkt=$featuredata->origwkt;
		}

		$gtype=$featuredata->gtype;
		$date=$featuredata->date;

		$name=$featuredata->name;

		$userpkey=$featuredata->userpkey;
		$feature_id=$featuredata->id;

		if($wkt!=""){
			$mywkt = geoPHP::load($wkt,"wkt");
			$newjson = $mywkt->out('json');
			$newjson = json_decode($newjson);
			$data['geometry']=$newjson;
		}

		foreach($featuredata as $key=>$value){

			if(	$key != "wkt" &&
				$key != "origwkt" &&
				$key != "gtype" &&
				$key != "bbox" &&
				$key != "geometrytype" &&
				$key != "userpkey"
				){

				$key=str_replace("json_","",$key);

				if(is_array(json_decode($value)) || is_object(json_decode($value))){

					$value=json_decode($value);

				}

				$data['properties'][$key]=$value;

			}

		}

		$data['type']="Feature";
		$data['properties']['self']="https://strabospot.org/db/feature/$feature_id";

		return $data;

	}

	public function baksingleSpotJSONFromFeatureDataShapefile($featuredata,$imagedata){

		if(!empty($imagedata)){
			$imagecount=0;
			$imagestuff=array();
			foreach($imagedata as $id){
				foreach($id as $key=>$value){
					if($this->testing){
						if($key!="userpkey" ){
							$imagestuff[$imagecount][$key]=$value;
						}
					}else{
						if($key!="userpkey" && $key!="origfilename" && $key!="filename" && $key!="imagesha1" ){
							$imagestuff[$imagecount][$key]=$value;
						}
					}
				}
				if($id->annotated=="1"){
					$imagestuff[$imagecount]['annotated']=true;
				}else{
					$imagestuff[$imagecount]['annotated']=false;
				}
				$imagestuff[$imagecount]['self']="https://strabospot.org/db/image/".$id->id;
				$imagecount++;
			}
			$data['properties']['images']=$imagestuff;
		}

		if($this->isarc){
			if($featuredata->origwkt!=""){
				$mywkt = geoPHP::load($featuredata->origwkt,"wkt");
				$newjson = $mywkt->out('json');
				$newjson = json_decode($newjson);
				$data['original_geometry']=$newjson;
				$wkt=$featuredata->wkt;
			}
		}else{
			$wkt=$featuredata->origwkt;
		}

		$gtype=$featuredata->gtype;
		$date=$featuredata->date;

		$name=$featuredata->name;

		$userpkey=$featuredata->userpkey;
		$feature_id=$featuredata->id;

		if($wkt!=""){
			$mywkt = geoPHP::load($wkt,"wkt");
			$newjson = $mywkt->out('json');
			$newjson = json_decode($newjson);
			$data['geometry']=$newjson;
		}

		foreach($featuredata as $key=>$value){

			if(	$key != "wkt" &&
				$key != "origwkt" &&
				$key != "gtype" &&
				$key != "bbox" &&
				$key != "geometrytype" &&
				$key != "userpkey"
				){

				$key=str_replace("json_","",$key);

				if(is_array(json_decode($value)) || is_object(json_decode($value))){

					$value=json_decode($value);

				}

				$data['properties'][$key]=$value;

			}

		}

		$data['type']="Feature";
		$data['properties']['self']="https://strabospot.org/db/feature/$feature_id";

		return $data;

	}

	public function singleSpotPGJSONFromFeatureData($featuredata,$imagedata){

		if(!empty($imagedata)){
			$imagecount=0;
			$imagestuff=array();
			foreach($imagedata as $id){
				foreach($id as $key=>$value){
					if($key!="userpkey" && $key!="origfilename" && $key!="filename" && $key!="imagesha1" ){
						$imagestuff[$imagecount][$key]=$value;
					}
				}
				if($id->annotated=="1"){
					$imagestuff[$imagecount]['annotated']=true;
				}else{
					$imagestuff[$imagecount]['annotated']=false;
				}
				$imagestuff[$imagecount]['self']="https://strabospot.org/db/image/".$id->id;
				$imagecount++;
			}
			$data['properties']['images']=$imagestuff;
		}

		$gtype=$featuredata->gtype;
		$date=$featuredata->date;

		$name=$featuredata->name;

		$userpkey=$featuredata->userpkey;
		$feature_id=$featuredata->id;

		//geometry -- can be real or pixel
		$wkt=$featuredata->origwkt;

		if($wkt!=""){
			$mywkt = geoPHP::load($wkt,"wkt");
			$newjson = $mywkt->out('json');
			$newjson = json_decode($newjson);
			$data['geometry']=$newjson;
		}

		//call this one real world -- store with spot
		$wkt=$featuredata->wkt;

		if($wkt!=""){
			$mywkt = geoPHP::load($wkt,"wkt");
			$newjson = $mywkt->out('json');
			$newjson = json_decode($newjson);
			$data['real_world_geometry']=$newjson;
		}

		foreach($featuredata as $key=>$value){

			if(	$key != "wkt" &&
				$key != "origwkt" &&
				$key != "gtype" &&
				$key != "bbox" &&
				$key != "geometrytype" &&
				$key != "userpkey"
				){

				$key=str_replace("json_","",$key);

				if(is_array(json_decode($value)) || is_object(json_decode($value))){

					$value=json_decode($value);

				}

				$data['properties'][$key]=$value;

			}

		}

		$data['type']="Feature";
		$data['properties']['self']="https://strabospot.org/db/feature/$feature_id";

		return $data;
	}

	/**
	 * Insert or update a spot
	 *
	 * @param string $injson JSON string containing spot data
	 * @param int|null $thisid Optional spot ID
	 * @param string $newuserpkey Optional new userpkey for the spot
	 * @param int|null $originalUploader Original uploader's pkey for image ownership transfer (collaboration)
	 */
	public function insertSpot($injson,$thisid=null,$newuserpkey="",$originalUploader=null){

		$spotstarttime=microtime(true);

		$upload = json_decode($injson);

		// strabosamples_linked is written by the server on download and is
		// never stored: drop any copy the client sends back, before anything
		// below (Neo4j, PG mirror, sample sync, changelog) can see it.
		require_once __DIR__ . '/../samplesdb/lib/field_linked_data.php';
		if(isset($upload->properties)) field_linked_strip_properties($upload->properties);
		// Part of the request (see saveDatasetSpot), never stored.
		if(isset($upload->properties)) unset($upload->properties->expected_modified_timestamp);

		$featuretype=$upload->type;

		$dbaction="new";

		$properties = $upload->properties;

		foreach($properties as $key=>$value){
			if($key=="id"){
				$thisid=(int)$value;
			}
		}

		if(empty($thisid)){
			foreach($properties as $key=>$value){
				if($key=="self"){
					$thisid = (int)end(explode("/",$value));
				}
			}

		}

		// Mutual exclusion for the findSpot-probe → createNode window; see
		// lockUploadKey. Keyed per (spot id, acting userpkey) — collaborative
		// controllers swap userpkey to the project owner before this call, so
		// concurrent owner+collaborator uploads of the same spot contend on
		// the same key. Released at the single return at the method tail.
		$spotLockKey = null;

		if(!is_int($thisid)){

			$dbaction = "interror";

		}elseif($thisid != ""){

			$spotLockKey = "spot:" . $thisid . ":" . $this->userpkey;
			$this->lockUploadKey($spotLockKey);

			$spotid=$this->findSpot($thisid);
			if($spotid){

				$dbaction = "update";

			}

		}

		//************************************************
		//create Spot jason and others here
		$newspot = array();

		/*
		*********************************************************
			This section is a bit confusing. Most Spots coming in
			will be as a member of a feature collection via the
			datasetspots controller. When these spots come in, the
			fixIncomingBasemaps function rolls through all spots
			and creates "wkt" and "origwkt" properties to turn pixel coordinates
			into real-world coordinates by getting the closest parent
			real-world coordinates. In this case, we don't want to use
			the geometry element to create the wkt. If the wkt property
			is not present, we should use the geometry element to create
			a wkt property.
		***********************************************************
		*/

		$hasgeometry="no";
		if($properties->wkt!=""){
			$wkt=$properties->wkt;
			$newspot["geometrytype"]=$upload->geometry->type;
			$newspot["wkt"]=$wkt;
			$hasgeometry="yes";
		}else{
			//use geoPHP to get WKT
			$mygeojson=$upload->geometry;
			$mygeojson=trim(json_encode($mygeojson));
			try {
				$mywkt=geoPHP::load($mygeojson,"json");
				$wkt = $mywkt->out('wkt');
				$newspot["geometrytype"]=$upload->geometry->type;
				$newspot["wkt"]=$wkt;
				$hasgeometry="yes";
			} catch (Exception $e) {
				$hasgeometry="no";
			}

		}

		// Mirror the computed wkt onto the properties object so the
		// strabosamples sample-sync helper (field_sample_sync_spot →
		// samples_field_extract_geom_from_spot) can extract lat/lng. The
		// sync is invoked AFTER Neo4j writes with $upload->properties as
		// its input, and the input rarely carries wkt — geometry comes
		// in as a GeoJSON object. Without this assignment, every new
		// Field upload would produce strabosamples rows with NULL
		// lat/lng. The 2026-06-05 fix corrected the migration path but
		// missed this live path; e2e_workflows.php B.1 surfaced it.
		if ($hasgeometry === "yes") {
			$upload->properties->wkt = $wkt;
		}

		if($properties->origwkt!=""){
			$newspot["origwkt"]=$properties->origwkt;
		}else{
			$newspot["origwkt"]=$wkt;
		}

		if($newuserpkey != ""){
			$newspot['userpkey']=(int)$newuserpkey;
		}else{
			$newspot['userpkey']=(int)$this->userpkey;
		}

		$newspot["id"]=$thisid;

		if($properties->name!=""){$newspot["name"]=$properties->name;}
		if($properties->date!=""){$newspot["date"]=$properties->date;}
		if($properties->notes!=""){$newspot["notes"]=$properties->notes;}
		if($properties->time!=""){$newspot["time"]=$properties->time;}
		if($properties->modified_timestamp!=""){$newspot["modified_timestamp"]=$properties->modified_timestamp;}
		if($properties->images_notes!=""){$newspot["images_notes"]=$properties->images_notes;}
		if($properties->spot_radius_units!=""){$newspot["spot_radius_units"]=$properties->spot_radius_units;}
		if($properties->spot_radius!=""){$newspot["spot_radius"]=$properties->spot_radius;}
		if($properties->image_basemap!=""){$newspot["image_basemap"]=$properties->image_basemap;}

		if($properties->orientation_data!=""){$newspot["json_orientation_data"]=json_encode($properties->orientation_data);}
		if($properties->rock_unit!=""){$newspot["json_rock_unit"]=json_encode($properties->rock_unit);}
		if($properties->samples!=""){$newspot["json_samples"]=json_encode($properties->samples);}
		if($properties->other_features!=""){$newspot["json_other_features"]=json_encode($properties->other_features);}
		if($properties->_3d_structures!=""){$newspot["json__3d_structures"]=json_encode($properties->_3d_structures);}
		if($properties->inferences!=""){$newspot["json_inferences"]=json_encode($properties->inferences);}
		if($properties->nest!=""){$newspot["json_nest"]=json_encode($properties->nest);}
		if($properties->trace!=""){$newspot["json_trace"]=json_encode($properties->trace);}

		if($properties->images!=""){$images=$properties->images;}

		foreach($properties as $key=>$value){
			if(!in_array($key, array("id","self","wkt","origwkt","name","date","notes","time","modified_timestamp","images_notes","spot_radius_units","spot_radius","image_basemap","orientation_data","rock_unit","samples","other_features","_3d_structures","inferences","nest","trace","images"))){
				if((is_array($value)||is_object($value))){$value=json_encode($value);}
				$newspot["$key"]=$value;
			}
		}

		if($dbaction=="new"){

			//********************************************************************
			// OK, we have some JSON formed and ready for Neo4j.
			// Let's POST to the REST API to create a node
			//********************************************************************
			$injson=json_encode($newspot);
			$spotid = $this->neodb->createNode($injson,"Spot");

			//********************************************************************
			// now add new node to spatial layer
			//********************************************************************
			if($hasgeometry=="yes"){
				//JMA 07/02/2018 Do we need spatial? Remove this for now
				//$this->neodb->addNodeToSpatial($spotid);
			}

			//********************************************************************
			// Now, load the additional elements...
			//********************************************************************
			$this->loadAdditionalNodes($spotid,$properties);

			//********************************************************************
			// Now, load images...
			//********************************************************************
			$this->loadImages($spotid,$images,$originalUploader);

			//********************************************************************
			// Finally, return original upload data + "self"
			//********************************************************************

			$upload->properties->self="https://strabospot.org/db/feature/$thisid";

			$upload->properties->id=$thisid;

			// StraboSearch live-sync (§5.3): index the spot BEFORE the sample
			// mirror below, so the spine sync's own search hook resolves field
			// links against the freshly indexed spot. No-ops during bulk
			// suppression (batch sync runs at end-of-dataset).
			require_once __DIR__ . '/lib/search_sync.php';
			field_search_sync_touch_spot($this->db, $this->neodb, $thisid, $newspot['userpkey']);

			// Mirror sample writes into strabosamples.* (samples/field-integration).
			// Helper handles rich/legacy detection, stub-skipping, and idempotent upsert.
			require_once __DIR__ . '/lib/sample_sync.php';
			field_sample_sync_spot(
				$this->db, $this->neodb,
				$upload->properties, $thisid, $newspot['userpkey'],
				isset($this->currentProjectStraboId) ? $this->currentProjectStraboId : null,
				isset($this->currentDatasetStraboId) ? $this->currentDatasetStraboId : null
			);

			$data=$upload;

		}elseif($dbaction=="update"){

			//********************************************************************
			// existing feature was found, update here
			// get feature so we can gather up bbox_abc and gtype
			//********************************************************************
			$querystring="match (s:Spot)
							WHERE s.id = $thisid and s.userpkey = $this->userpkey
							optional match (s)-[r:HAS_IMAGE]->(i:Image)
							with s, collect(i) as i
							RETURN s,i;";

			$record=$this->neodb->getRecord($querystring);

			$s = $record->get("s");
			$s = $s->values();

			$bbox = json_encode($s["bbox"]);

			$dbmodified = (int)$s["modified_timestamp"];

			if($s["gtype"]!=""){
				$newspot["gtype"] = $s["gtype"];
			}

			$injson=json_encode($newspot,JSON_PRETTY_PRINT);

			if($featuretype==""){

				// bad body sent, error
				$data["Error"] = "Invalid body JSON sent.";

			}else{

				$inmodified = (int)$newspot["modified_timestamp"];

				if($dbmodified > 0 && $inmodified > 0 && $dbmodified > $inmodified){

					//********************************************************************
					//db side is newer, let's return spot here, using $record from above
					//********************************************************************
					$data = $this->singleSpotJson($record);

					//$this->logToFile("just return","SPOT");

				}else{

					//********************************************************************
					//db side is not newer, let's update spot here
					//********************************************************************

					//$this->logToFile("actually update","SPOT");

					//$this->logToFile($injson,"INJSON");

					//first, delete existing relationships
					$this->neodb->query("match (sp:Spot {id:$thisid,userpkey:$this->userpkey})
										optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)
										optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)-[aor:HAS_ASSOCIATED_ORIENTATION]->(ao:Orientation)
										optional match (sp)-[rur:HAS_ROCK_UNIT]->(ru:RockUnit)
										optional match (sp)-[htr:HAS_TRACE]->(trace:Trace)
										optional match (sp)-[hir:HAS_IMAGE]->(image:Image)
										optional match (sp)-[sr:HAS_SAMPLE]->(s:Sample)
										optional match (sp)-[ofr:HAS_OTHER_FEATURE]->(of:OtherFeature)
										optional match (sp)-[tdr:HAS_3D_STRUCTURE]->(td:_3DStructure)
										optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)
										optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)-[rr:HAS_RELATIONSHIP]->(r:Relationship)
										delete aor,ao,or,o,rur,ru,htr,trace,sr,s,ofr,of,tdr,td,rr,r,ir,i,hir
										");

					$this->neodb->updateNode($spotid,$injson,"Spot");

					if($hasgeometry=="yes"){
						//JMA 07/02/2018 Do we need spatial? Remove this for now
						//$this->neodb->addNodeToSpatial($spotid);
					}

					if($bbox!=""){
						$this->neodb->query("match (s:Spot) where id(s)=$spotid set s.bbox=$bbox return id(s)");
					}

					//********************************************************************
					//now load additional nodes
					//********************************************************************
					$this->loadAdditionalNodes($spotid,$properties);

					//********************************************************************
					// Now, load images...
					//********************************************************************

					$this->loadImages($spotid,$images,$originalUploader);

					$upload->properties->self="https://strabospot.org/db/feature/$thisid";
					$data=$upload;

					// StraboSearch live-sync (§5.3): index before the sample
					// mirror — same ordering rationale as the create branch.
					require_once __DIR__ . '/lib/search_sync.php';
					field_search_sync_touch_spot($this->db, $this->neodb, $thisid, $newspot['userpkey']);

					// Mirror sample writes into strabosamples.* (samples/field-integration).
					require_once __DIR__ . '/lib/sample_sync.php';
					field_sample_sync_spot(
						$this->db, $this->neodb,
						$upload->properties, $thisid, $newspot['userpkey'],
						isset($this->currentProjectStraboId) ? $this->currentProjectStraboId : null,
						isset($this->currentDatasetStraboId) ? $this->currentDatasetStraboId : null
					);

				}

			}//end if featuretype==""

		}elseif($dbaction=="interror"){

			$data["Error"] = "Feature ID must be integer.";

		}

		if($spotLockKey !== null){
			$this->unlockUploadKey($spotLockKey);
		}

		$totalspottime = microtime(true)-$spotstarttime;
		//$this->logToFile("insertSpot took: ".$totalspottime." secs","TOTAL SPOT TIME");

		return $data;

	}

	public function buildDatasetRelationships($datasetid){
		$datasetid = $this->nodeId($datasetid);

		$record = $this->neodb->getRecord("match (p:Project)-[r:HAS_DATASET]->(d:Dataset) where d.id=$datasetid and d.userpkey=$this->userpkey return p");
		$projectid = $this->neodb->get_var("match (p:Project)-[HAS_DATASET]->(d:Dataset) where d.id=$datasetid return p.id");

		$this->buildRelationshipsFromRecord($record,$projectid,$datasetid);

	}

	public function deleteDatasetRelationships($datasetid){
		$datasetid = $this->nodeId($datasetid);

		$this->neodb->query("match ()-[r:IS_TAGGED]->() where r.datasetid=$datasetid and r.userpkey=$this->userpkey delete r");
		$this->neodb->query("match ()-[r:IS_RELATED_TO]->() where r.datasetid=$datasetid and r.userpkey=$this->userpkey delete r");

	}

	public function buildProjectRelationships($projectid){
		$projectid = $this->nodeId($projectid);

		$record = $this->neodb->getRecord("match (p:Project) where p.id=$projectid and p.userpkey=$this->userpkey return p");
		$datasetid = $this->neodb->get_var("match (p:Project)-[HAS_DATASET]->(d:Dataset) where p.id=$projectid return d.id");

		$projectstarttime=microtime(true);

		//$this->buildRelationshipsFromRecord($record,$projectid,$datasetid); 20251205

		$totalprojecttime = microtime(true)-$projectstarttime;
		//$this->logToFile("buildRelationshipsFromRecord took: ".$totalprojecttime." secs","Project Time");

	}

	public function buildRelationshipsFromRecord($record,$projectid,$datasetid){ //accepts project record and creates relationships/tags

		//JMA 20250708
		//if($record!=""){
		if($record=="foobar"){

			$values = $record->get("p")->values();
			$projectid = (int)$values["id"];

			$projectstarttime=microtime(true);

			$json_relationships = $values["json_relationships"];
			if($json_relationships!=""){
				$relationships = json_decode($json_relationships);
				foreach($relationships as $r){

					$sidea = $r->a;
					$fromids = $this->getIDsFromArray($sidea);

					$sideb = $r->b;
					$toids = $this->getIDsFromArray($sideb);

					$types = $r->types;

					foreach($fromids as $fromid){

						foreach($types as $type){

							foreach($toids as $toid){

								unset($reljson);
								if($r->id!=""){$reljson["id"]=(int)$r->id;}
								if($r->name!=""){$reljson["name"]=$r->name;}
								if($r->deformation_event!=""){$reljson["deformation_event"]=$r->deformation_event;}
								$reljson["datasetid"]=(int)$datasetid; //don't need this. Let's deal with tags/relationships at project level ???
								$reljson["projectid"]=(int)$projectid;
								$reljson["userpkey"]=$this->userpkey;
								$reljson["relationship_type"]=$type;
								$reljson = json_encode($reljson);
								$reljson = $this->escape($reljson);

								$this->neodb->query("MATCH (a".$fromid[1]." { id:".$fromid[0].", userpkey:$this->userpkey }), (b".$toid[1]." { id:".$toid[0].", userpkey:$this->userpkey }) CREATE UNIQUE (a)-[r:IS_RELATED_TO $reljson]-(b) RETURN r");

							}

						}

					}

				}
			}

			$totalprojecttime = microtime(true)-$projectstarttime;
			//$this->logToFile("relationships took: ".$totalprojecttime." secs","Project Time");

			$projectstarttime=microtime(true);

			$json_tags = $values["json_tags"];
			if($json_tags!=""){

				$tags = json_decode($json_tags);
				foreach($tags as $t){

					$toid=(int)$t->id;

					unset($tagjson);
					$tagjson["id"]=(int)$t->id;
					$tagjson["datasetid"]=(int)$datasetid;
					$tagjson["projectid"]=(int)$projectid;
					$tagjson["userpkey"]=$this->userpkey;
					$tagjson = json_encode($tagjson);
					$tagjson = $this->escape($tagjson);

					$fromids = $this->getIDsFromArray($t);

					foreach($fromids as $fromid){
						if($fromid[1]==""){$fromid[1]=":Strabo";}
						$this->neodb->query("MATCH (a".$fromid[1]." { id:".$fromid[0].", userpkey:$this->userpkey }), (b:Tag { id:".$toid.", userpkey:$this->userpkey }) CREATE UNIQUE (a)-[r:IS_TAGGED $tagjson]-(b) RETURN r");
					}

				}

			}

			$totalprojecttime = microtime(true)-$projectstarttime;
			//$this->logToFile("tags took: ".$totalprojecttime." secs","Project Time");

		}
	}

	public function getIDsFromArray($array){ //returns array of spot/feature/tag ids from a relationships "side" (a/b)

		$ids = array();

		$spots = $array->spots;
		if($spots){
			foreach($spots as $s){
				$ids[]=array((int)$s,":Spot");
			}
		}

		$features = $array->features;
		if($features){
			foreach($features as $feat){
				foreach($feat as $f){
					$ids[]=array((int)$f,"");
				}
			}
		}

		$tags = $array->tags;
		if($tags){
			foreach($tags as $t){
				$ids[]=array((int)$t,":Tag");
			}
		}

		return $ids;
	}

	/**
	 * Load images and link them to a spot
	 *
	 * @param int $spotid The Neo4j ID of the spot to link images to
	 * @param array $images Array of image objects to link
	 * @param int|null $originalUploader The original uploader's pkey (for collaboration ownership transfer)
	 *        When provided, this allows finding images uploaded by a collaborator and transferring
	 *        ownership to the project owner (stored in $this->userpkey after setuserpkey())
	 */
	public function loadImages($spotid, $images, $originalUploader = null){

		if($images!=""){

			foreach($images as $image){

				if($image->id){
					$imageid=(int)$image->id;
				}

				if($image->straboid){
					$imageid=(int)$image->straboid;
				}

				unset($injson);

				foreach($image as $key=>$value){
					// 0 is a value: a level photo has a plunge of 0, one facing due north a trend of 0
					if($key!="self" && ($value!=null || $value===0 || $value===0.0)){
						if($key=="straboid"){$key='id';}
						if($key=="id"){
							$injson[$key]=(int)$value;
						}else{
							$injson[$key]=$value;
						}
					}
				}

				// Set ownership to current userpkey (may be owner after setuserpkey for collaboration)
				$injson["userpkey"]=$this->userpkey;

				//********************************************************************
				// check to see if image already exists
				// For collaboration: try original uploader's images first, then current user's
				//********************************************************************
				$neoid = "";
				if($imageid!=""){
					// First try to find by current userpkey (owner or normal user)
					$querystring = "MATCH (n:Image) WHERE n.id=$imageid and n.userpkey = $this->userpkey RETURN id(n);";
					$neoid = $this->neodb->get_var($querystring);

					// If not found and we have original uploader, try their images (collaboration scenario)
					if($neoid == "" && $originalUploader !== null && $originalUploader != $this->userpkey){
						$querystring = "MATCH (n:Image) WHERE n.id=$imageid and n.userpkey = $originalUploader RETURN id(n);";
						$neoid = $this->neodb->get_var($querystring);
					}
				}

				if($neoid!=""){

					// Determine which userpkey to query with (may be original uploader for collab)
					$imageOwner = $this->userpkey;
					if($originalUploader !== null && $originalUploader != $this->userpkey){
						// Check if image belongs to original uploader
						$testQuery = "MATCH (n:Image) WHERE id(n)=$neoid and n.userpkey = $originalUploader RETURN count(n);";
						if($this->neodb->get_var($testQuery) > 0){
							$imageOwner = $originalUploader;
						}
					}

					$querystring = "MATCH (n:Image) WHERE n.id=$imageid and n.userpkey = $imageOwner RETURN n;";
					$body = $this->neodb->getNode($querystring);

					foreach($body as $key=>$value){
						if($value != ""){
							if($key!="caption" && $key!="title"){
								$injson[$key] = $value;
							}
						}
					}

					// Preserve created_by if exists, otherwise set to original uploader or image owner
					if(!isset($injson['created_by']) || $injson['created_by'] == ""){
						$injson['created_by'] = $originalUploader !== null ? $originalUploader : $imageOwner;
					}

					// Transfer ownership to project owner (current userpkey after setuserpkey)
					$injson['userpkey'] = $this->userpkey;

					$injson = json_encode($injson);

					$self = $this->neodb->updateNode($neoid,$injson,"Image");

					//********************************************************************
					// Now link image to spot
					//********************************************************************
					$this->neodb->addRelationship($spotid, $neoid, "HAS_IMAGE","Spot","Image");

				}else{

					// Image doesn't exist, create new image here
					// Set created_by to original uploader or current user
					if(!isset($injson['created_by'])){
						$injson['created_by'] = $originalUploader !== null ? $originalUploader : $this->userpkey;
					}

					$injson=json_encode($injson);

					//********************************************************************
					// OK, we have some JSON formed and ready for Neo4j.
					// Let's create a node
					//********************************************************************
					$imageid = $this->neodb->createNode($injson,"Image");

					//********************************************************************
					// Now link image to spot
					//********************************************************************
					$this->neodb->addRelationship($spotid, $imageid, "HAS_IMAGE","Spot","Image");

				}

			}

		}

	}

	public function loadAdditionalNodes($spotid,$properties){

		//orientation_data
		if($properties->orientation_data!=""){
			//associated_orientation
			foreach($properties->orientation_data as $od){
				unset($thisod);
				unset($associated_orientations);
				foreach($od as $key=>$value){
					if($key=="id"){$value = (int)$value;}
					if($key!="associated_orientation"){
						if($value!=""){
							if(is_array($value)){$value=json_encode($value);}
							$thisod[$key]=$value;
						}
					}else{
						$associated_orientations=$value;
					}
				}

				//put in node
				$thisod["userpkey"]=$this->userpkey;
				$ojson = json_encode($thisod);
				$oid = $this->neodb->createNode($ojson,"Orientation");
				$this->neodb->addRelationship($spotid, $oid, "HAS_ORIENTATION","Spot","Orientation");

				if($associated_orientations){
					foreach($associated_orientations as $ao){
						unset($thisao);
						foreach($ao as $key=>$value){
							if($key=="id"){$value = (int)$value;}
							if($value!=""){
								if(is_array($value)){$value=json_encode($value);}
								$thisao[$key]=$value;
							}
						}
						$thisao["userpkey"]=$this->userpkey;
						$aojson = json_encode($thisao);
						$aoid = $this->neodb->createNode($aojson,"Orientation");
						$this->neodb->addRelationship($oid, $aoid, "HAS_ASSOCIATED_ORIENTATION","Orientation","Orientation");
					}
				}
			}
		}

		//rock_unit
		if($properties->rock_unit!=""){
			unset($thisru);
			foreach($properties->rock_unit as $key=>$value){
				if($key=="id"){$value = (int)$value;}
				if($value!=""){
					if(is_array($value)){$value=json_encode($value);}
					$thisru[$key]=$value;
				}
			}

			//put in node
			$thisru["userpkey"]=$this->userpkey;
			$rujson = json_encode($thisru);
			$ruid = $this->neodb->createNode($rujson,"RockUnit");
			$this->neodb->addRelationship($spotid, $ruid, "HAS_ROCK_UNIT","Spot","RockUnit");

		}

		//samples
		if($properties->samples!=""){
			foreach($properties->samples as $samp){
				unset($thissamp);
				foreach($samp as $key=>$value){
					// Sample ids may be strings (UUIDs from the samples system);
					// only cast the all-digit legacy form. An unconditional (int)
					// turned UUID ids into 0/truncated garbage on the :Sample node.
					if($key=="id" && ctype_digit((string)$value)){$value = (int)$value;}
					if($value!=""){
						if(is_array($value)){$value=json_encode($value);}
						$thissamp[$key]=$value;
					}
				}

				//put in node
				$thissamp["userpkey"]=$this->userpkey;
				$sampjson = json_encode($thissamp);
				$sampid = $this->neodb->createNode($sampjson,"Sample");
				$this->neodb->addRelationship($spotid, $sampid, "HAS_SAMPLE","Spot","Sample");

			}
		}

		//other_features
		if($properties->other_features!=""){
			foreach($properties->other_features as $of){
				unset($thisof);
				foreach($of as $key=>$value){
					if($key=="id"){$value = (int)$value;}
					if($value!=""){
						if(is_array($value)){$value=json_encode($value);}
						$thisof[$key]=$value;
					}
				}

				//put in node
				$thisof["userpkey"]=$this->userpkey;
				$ofjson = json_encode($thisof);
				$ofid = $this->neodb->createNode($ofjson,"OtherFeature");
				$this->neodb->addRelationship($spotid, $ofid, "HAS_OTHER_FEATURE","Spot","OtherFeature");

			}
		}

		//_3d_structures
		if($properties->_3d_structures!=""){
			foreach($properties->_3d_structures as $tds){
				unset($thistds);
				foreach($tds as $key=>$value){
					if($key=="id"){$value = (int)$value;}
					if($value!=""){
						if(is_array($value)){$value=json_encode($value);}
						$thistds[$key]=$value;
					}
				}

				//put in node
				$thistds["userpkey"]=$this->userpkey;
				$tdsjson = json_encode($thistds);
				$tdsid = $this->neodb->createNode($tdsjson,"_3DStructure");
				$this->neodb->addRelationship($spotid, $tdsid, "HAS_3D_STRUCTURE","Spot","_3DStructure");

			}
		}

		//inferences
		if($properties->inferences!=""){
			unset($thisinference);
			unset($inferencerelationships);
			foreach($properties->inferences as $key=>$value){
				if($key=="id"){$value = (int)$value;}
				if($key!="relationships"){
					if($value!=""){
						if(is_array($value)){$value=json_encode($value);}
						$thisinference[$key]=$value;
					}
				}else{
					$inferencerelationships=$value;
				}
			}

			//put in node
			$thisinference["userpkey"]=$this->userpkey;
			$infrerencejson = json_encode($thisinference);
			$inferenceid = $this->neodb->createNode($infrerencejson,"Inference");
			$this->neodb->addRelationship($spotid, $inferenceid, "HAS_INFERENCE","Spot","Inference");

			if($inferencerelationships){
				foreach($inferencerelationships as $ir){
					unset($thisir);
					foreach($ir as $key=>$value){
						if(is_numeric($value)){$value=(float)$value;}
						if($value!=""){
							if(is_array($value)){$value=json_encode($value);}
							$thisir[$key]=$value;
						}
					}

					$thisir["userpkey"]=$this->userpkey;
					$irjson = json_encode($thisir);
					$irid = $this->neodb->createNode($irjson,"Relationship");
					$this->neodb->addRelationship($inferenceid, $irid, "HAS_RELATIONSHIP","Inference","Relationship");

				}
			}

		}

		//trace
		if($properties->trace!=""){
			unset($thistrace);
			foreach($properties->trace as $key=>$value){
				if($key=="id"){$value = (int)$value;}
				if($value!=""){
					if(is_array($value)){$value=json_encode($value);}
					$thistrace[$key]=$value;
				}
			}

			//put in node
			$thistrace["userpkey"]=$this->userpkey;
			$tracejson = json_encode($thistrace);
			$traceid = $this->neodb->createNode($tracejson,"Trace");
			$this->neodb->addRelationship($spotid, $traceid, "HAS_TRACE","Spot","Trace");

		}

	}

	public function getSingleDataset($feature_id){
		$feature_id = $this->nodeId($feature_id);

		//$querystring = "MATCH (n:Dataset) WHERE n.id = $feature_id RETURN n;"; //JMA 2023-03-20
		$querystring = "MATCH (n:Dataset) WHERE n.id = $feature_id and n.userpkey = $this->userpkey RETURN n;";
		$featuredata = $this->neodb->getNode($querystring);

		$count=count($featuredata ?? array());

		if($count > 0){

			$data = $this->singleDatasetJSON($featuredata);

		}else{
			//Error, sample not found
			$data["Error"] = "Dataset $feature_id not found.";
		}

		return $data;

	}

	public function singleDatasetJson($featuredata){

			$id = $featuredata["id"];

			foreach($featuredata as $key=>$value){

				if(	$key != "wkt" &&
					$key != "gtype" &&
					$key != "bbox_abc" &&
					$key != "featuretype" &&
					$key != "geometrytype" &&
					$key != "coordinates" &&
					$key != "userpkey" &&
					$key != "collaboratorpkey" && // deprecated, kept for backwards compat
					$key != "created_by" && // new ownership field
					$key != "folder" &&
					$key != "centroidzz" &&
					$key != "datasettypezz" &&
					$key != "datecreated"
					){

					if($key=="featurename"){$key="name";}

					$data[$key]=$value;

				}

			}

			if($data['id']==""){$data['id']=$id;}

			$data['self']="https://strabospot.org/db/dataset/$id";

			return $data;
	}

	public function findDataset($feature_id){
		$feature_id = $this->nodeId($feature_id);

		$querystring = "MATCH (n:Dataset) WHERE n.id = $feature_id and n.userpkey = $this->userpkey RETURN id(n);";

		$datasetid = $this->neodb->get_var($querystring);

		if($datasetid != ""){
			return $datasetid;
		}else{
			return false;
		}

	}

	public function getProjectFromDatasetId($datasetid){

		$projectid = $this->getProjectID($datasetid);
		if($projectid){
			return $this->getProject($projectid);
		}else{
			return null;
		}

	}

	public function getDatasetId($spotid){
		$spotid = $this->nodeId($spotid);

		if($this->userpkey!=99999){
			$userpkeystring=" {userpkey:$this->userpkey}";
		}

		$datasetid = $this->neodb->get_var("Match (d:Dataset)-[HAS_SPOT]->(s:Spot".$userpkeystring.") where s.id = $spotid return d.id");
		return $datasetid;
	}

	public function getProjectId($datasetid){
		$datasetid = $this->nodeId($datasetid);

		if($this->userpkey!=99999){
			$userpkeystring=" {userpkey:$this->userpkey}";
		}

		$query = "match (p:Project".$userpkeystring.")-[:HAS_DATASET]->(d:Dataset {id:$datasetid}) return p.id";

		$datasetid = $this->neodb->get_var($query);

		return $datasetid;

	}

	public function getImageFilenameOld($imageid){
		$imageid = $this->nodeId($imageid);
		$filename = $this->neodb->get_var("match (i:Image {id:$imageid}) return i.filename"); //open up due to search
		return $filename;

	}

	public function getImageFilename($imageid){
		$imageid = $this->nodeId($imageid);

		$foundfilename="";
		$filenames = $this->neodb->get_results("match (i:Image {id:$imageid}) where i.filename <> \"\" return i.filename"); //open up due to search

		foreach($filenames as $fn){
			$foundfile = $fn->get("i.filename");
			if(file_exists("/srv/app/www/dbimages/$foundfile")){
				$foundfilename=$foundfile;
			}
		}

		return $foundfilename;

	}

	public function getProjectIdFromSpotId($spotid){

		$spotid = (int)$spotid;
		$projectid = $this->neodb->get_var("match (p:Project {userpkey:$this->userpkey})-[:HAS_DATASET]->(d:Dataset)-[HAS_SPOT]->(s:Spot {id:$spotid,userpkey:$this->userpkey}) return p.id");
		return $projectid;

	}

	/**
	 * Remove spots a few at a time, with everything that hangs on them
	 * (orientations, samples, traces, other features, 3D structures,
	 * inferences, the links to their photos and datasets), then the photos no
	 * spot holds any more.
	 *
	 * The four whole-project / whole-dataset deletes below used to remove
	 * every spot in ONE Neo4j transaction. A project with very large line work
	 * (41 MB of shapefile contours in 465 spots, 2026-12-01) ran Neo4j out of
	 * memory that way: "Database panic", every write refused until a restart.
	 * They now call this first; their own query then finds no spots left and
	 * removes the rest (datasets, tags, the project) as before.
	 *
	 * @param string $match Cypher that matches the spots as "sp", for example
	 *                      "match (d:Dataset)-[:HAS_SPOT]->(sp:Spot) where d.id = 1 and d.userpkey = 2"
	 */
	private function deleteSpotsInBatches($match){
		$images = array();
		$last = "";
		while(true){
			$rows = $this->neodb->get_results("$match return distinct id(sp) as n limit 10");
			if(empty($rows)) break;
			$ids = array();
			foreach($rows as $row){ $ids[] = (int)$row->get("n"); }
			$in = implode(",", $ids);
			if($in === $last) break; // the same spots again: nothing was removed, do not loop for ever
			$last = $in;
			$imgrows = $this->neodb->get_results("match (sp:Spot)-[:HAS_IMAGE]->(img:Image) where id(sp) in [$in] return distinct id(img) as n");
			if(!empty($imgrows)){
				foreach($imgrows as $row){ $images[(int)$row->get("n")] = true; }
			}
			// first what hangs two steps away, then what hangs on the spot, then its links, then the spot
			$this->neodb->query("match (sp:Spot)-[:HAS_ORIENTATION]->(:Orientation)-[r:HAS_ASSOCIATED_ORIENTATION]->(x) where id(sp) in [$in] delete r, x");
			$this->neodb->query("match (sp:Spot)-[:HAS_INFERENCE]->(:Inference)-[r:HAS_RELATIONSHIP]->(x) where id(sp) in [$in] delete r, x");
			foreach(array("HAS_ORIENTATION"=>"Orientation","HAS_ROCK_UNIT"=>"RockUnit","HAS_TRACE"=>"Trace","HAS_SAMPLE"=>"Sample","HAS_OTHER_FEATURE"=>"OtherFeature","HAS_3D_STRUCTURE"=>"_3DStructure","HAS_INFERENCE"=>"Inference") as $rel=>$label){
				$this->neodb->query("match (sp:Spot)-[r:$rel]->(x:$label) where id(sp) in [$in] delete r, x");
			}
			$this->neodb->query("match (sp:Spot)-[r]-() where id(sp) in [$in] delete r");
			$this->neodb->query("match (sp:Spot) where id(sp) in [$in] delete sp");
		}
		// a photo's record goes once no spot holds it (a photo can sit on two spots)
		foreach(array_chunk(array_keys($images), 200) as $chunk){
			$this->neodb->query("match (img:Image) where id(img) in [".implode(",", $chunk)."] and not (img)--() delete img");
		}
	}

	public function deleteSingleDataset($datasetid){
		$datasetid = $this->nodeId($datasetid);

		//first, get projecid and create version
		if($projectid=$this->getProjectId($datasetid)){
			$this->createVersion($projectid);
		}

		// A spot that also sits in another dataset (two devices uploading the
		// same spot into two datasets) stays there: only its link to this
		// dataset goes. Before 2026-12-01 such a spot made the whole delete
		// fail (Neo4j refuses to delete a node that still has a link).
		$datasetid = (int)$datasetid;
		$this->neodb->query("match (d:Dataset)-[r:HAS_SPOT]->(sp:Spot)<-[:HAS_SPOT]-(o:Dataset) where d.userpkey=$this->userpkey and d.id=$datasetid and id(o) <> id(d) delete r");

		// Mirror sample removal into strabosamples.* BEFORE the bulk Neo4j
		// delete (spots still exist + json_samples readable). The DETACH
		// DELETE below never reaches Field's per-spot remove hook, so without
		// this the dataset's mirrored samples would be orphaned.
		require_once __DIR__ . '/lib/sample_sync.php';
		field_sample_sync_remove_dataset($this->db, $this->neodb, $datasetid, $this->userpkey);

		// StraboSearch live-sync (§5.3): drop the dataset's spots from the
		// index. Pre-delete — spot ids are only enumerable while the graph
		// still has them (item_hit carries no dataset id).
		require_once __DIR__ . '/lib/search_sync.php';
		field_search_sync_remove_dataset($this->db, $this->neodb, $datasetid, $this->userpkey);

		//next, delete images;
		$rows=$this->neodb->query("match (d:Dataset)
						where d.userpkey=$this->userpkey and d.id=$datasetid
						match (d)-[dsetr:HAS_SPOT]->(sp:Spot)
						match (sp)-[hir:HAS_IMAGE]->(img:Image)
						return img;
						");

		if(!empty($rows)){
			foreach($rows as $row){
				$image=$row->get("img");
				$image=(object)$image->values();
				$filename=$image->filename;
				//unlink("/srv/app/www/dbimages/$filename");
			}
		}

		$this->neodb->query("match ()-[r:IS_RELATED_TO {datasetid:$datasetid,userpkey:$this->userpkey}]-() delete r;");

		$this->neodb->query("match ()-[rr:IS_TAGGED {datasetid:$datasetid,userpkey:$this->userpkey}]-() delete rr;");

		$this->neodb->query("match (d:Dataset)-[HAS_SPOT]->(s:Spot)-[r:IS_TAGGED]->() where d.id = $datasetid delete r;");

		$this->deleteSpotsInBatches("match (d:Dataset)-[:HAS_SPOT]->(sp:Spot) where d.userpkey=$this->userpkey and d.id=$datasetid");

		$this->neodb->query("match (d:Dataset)
						where d.userpkey=$this->userpkey and d.id=$datasetid
						OPTIONAL MATCH (p)-[hdr:HAS_DATASET]-(d)
						optional match (d)-[dsetr:HAS_SPOT]->(sp:Spot)
						optional match (spat)-[orrr:RTREE_REFERENCE]->(sp)
						optional match (sp)-[hir:HAS_IMAGE]->(img:Image)
						optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)
						optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)-[aor:HAS_ASSOCIATED_ORIENTATION]->(ao:Orientation)
						optional match (sp)-[rur:HAS_ROCK_UNIT]->(ru:RockUnit)
						optional match (sp)-[htr:HAS_TRACE]->(trace:Trace)
						optional match (sp)-[sr:HAS_SAMPLE]->(s:Sample)
						optional match (sp)-[ofr:HAS_OTHER_FEATURE]->(of:OtherFeature)
						optional match (sp)-[tdr:HAS_3D_STRUCTURE]->(td:_3DStructure)
						optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)
						optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)-[rr:HAS_RELATIONSHIP]->(r:Relationship)
						delete rr,r,ir,i,tdr,td,ofr,of,sr,s,htr,trace,rur,ru,aor,ao,or,o,hir,img,orrr,dsetr,sp,hdr,d
						");

		$this->deletePGDataset($datasetid);

	}

	public function datasetExistsInOtherProject($datasetid,$projectid){
		$datasetid = $this->nodeId($datasetid);
		$projectid = $this->nodeId($projectid);

		$count = $this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset {id:$datasetid,userpkey:$this->userpkey}) where p.id <> $projectid return count(*)");

		if($count > 0){
			return true;
		}else{
			return false;
		}

	}

	public function spotExistsInOtherDataset($spotid,$datasetid){
		$spotid = $this->nodeId($spotid);
		$datasetid = $this->nodeId($datasetid);

		$count = $this->neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(s:Spot {id:$spotid,userpkey:$this->userpkey}) where d.id <> $datasetid return count(*)");

		if($count > 0){
			return true;
		}else{
			return false;
		}
	}

	/**
	 * Insert or update a dataset.
	 *
	 * Authorization is handled by controllers using CollaborationAuth service.
	 * This method assumes the caller has already verified edit permissions.
	 *
	 * @param string $injson JSON data for the dataset
	 * @param int|null $feature_id Dataset ID (optional, can be in JSON)
	 * @param int|null $originalUploader The pkey of the user creating this dataset (for created_by tracking)
	 * @return object The created/updated dataset data
	 */
	public function insertDataset($injson, $feature_id=null, $originalUploader=null){

		// Get id from json in case $feature_id supplied is null (from url)
		$thisjson = json_decode($injson);
		if(isset($thisjson->expected_modified_timestamp)){
			// Part of the request (see expectedTimestamp), never stored.
			unset($thisjson->expected_modified_timestamp);
			$injson = json_encode($thisjson);
		}
		if($thisjson->id != ""){
			$feature_id = $thisjson->id;
		}

		// Mutual exclusion for the getDatasetById-probe → createNode window;
		// see lockUploadKey. Released at the single return at the method tail.
		$datasetLockKey = null;

		// Look for existing dataset by ID
		// New model: userpkey = project owner, created_by = who can edit
		// Look for dataset where userpkey matches OR created_by matches current user
		$dataset = null;
		if($feature_id != ""){
			$datasetLockKey = "dataset:" . (int)$feature_id . ":" . $this->userpkey;
			$this->lockUploadKey($datasetLockKey);

			// First try by userpkey (owner's dataset)
			$dataset = $this->getDatasetById($feature_id);
		}

		if($dataset && $dataset->id != ""){ // Dataset already exists - UPDATE

			// Grab the neoid so we can update the node
			$neoid = $dataset->neoid;
			unset($dataset->neoid);

			// Feature found, update
			$node = $dataset;

			// The existing values the update below reads. Node keys never become variables (2026-10-21).
			$modified_timestamp = $node->modified_timestamp ?? null;
			$id = $node->id ?? null;
			$datecreated = $node->datecreated ?? null;

			if($modified_timestamp == ""){
				$modified_timestamp = 999;
			}

			$upload = json_decode($injson);
			unset($injson);
			unset($upload->apiformat);

			foreach($upload as $key=>$value){
				if($key != "id" && $key != "featureid" && $key != "self"){
					if(is_array($value)){
						$value = json_encode($value);
					}
					$injson[$key]=$value;
				}
			}

			if($id != ""){
				$injson['id'] = (int)$id;
			}

			if($datecreated == ""){
				$datecreated = time();
			}

			$injson['datecreated'] = $datecreated;
			$injson['datasettype'] = "app";

			// Normalize ownership to the acting user. getDatasetById only returns
			// a node the acting user owns or that lives in a project they own, so
			// $this->userpkey is always the rightful owner here (the project owner
			// during a collaborative upload — controllers swap it before calling).
			// Assigning it heals any node whose userpkey was left as the
			// collaborator's, which is the state that produced duplicate dataset
			// nodes. created_by is preserved so the original creator is retained.
			$injson['userpkey'] = $this->userpkey;
			if(isset($dataset->created_by)){
				$injson['created_by'] = $dataset->created_by;
			}

			$inmodified_timestamp = $injson['modified_timestamp'];

			$injson = json_encode($injson);

			// $modified_timestamp holds the EXISTING server timestamp (extracted
			// from the dataset node above). Only overwrite when the incoming copy
			// is strictly newer; otherwise leave the server copy untouched and
			// return it. Do NOT reset $modified_timestamp to 0 here — that made the
			// comparison always true and overwrote the dataset regardless of age.
			if($inmodified_timestamp > $modified_timestamp){
				$self = $this->neodb->updateNode($neoid, $injson, "Dataset");
				$upload->modified_on_server = true;
			}else{
				$upload->modified_on_server = false;
			}

			$upload->self = "https://strabospot.org/db/dataset/$feature_id";

			$data = $upload;

		}else{
			// Either feature_id not provided, or not found - CREATE NEW
			if($feature_id == ""){
				$mytime = time();
				$myrand = rand(1000, 9999);
				$feature_id = $mytime . $myrand;
			}

			$feature_id = (int) $feature_id;

			$upload = json_decode($injson);
			unset($injson);

			foreach($upload as $key=>$value){
				if($key != "id" && $key != "featureid" && $key != "self"){
					if(is_array($value)){
						$value = json_encode($value);
					}
					$injson[$key]=$value;
				}
			}

			$datecreated = time();
			$injson['datecreated'] = $datecreated;

			$injson['id'] = $feature_id;
			$injson['userpkey'] = $this->userpkey; // Project owner (set by controller)

			// Set created_by to track who created this dataset
			// If originalUploader provided, use it; otherwise use current userpkey
			$injson['created_by'] = $originalUploader ?? $this->userpkey;

			$injson['datasettype'] = "app";

			$injson = json_encode($injson, JSON_PRETTY_PRINT);

			$newdatasetid = $this->neodb->createNode($injson, "Dataset");

			$upload->datasettype = "app";
			$upload->self = "https://strabospot.org/db/dataset/$feature_id";

			$upload->modified_on_server = true;

			header("Feature created", true, 201);
			$data = $upload;

		}

		if($datasetLockKey !== null){
			$this->unlockUploadKey($datasetLockKey);
		}

		return $data;

	}

	/**
	 * Get the dataset the current user is authorized to upsert, by ID.
	 *
	 * Matches a node in either of two cases:
	 *   (a) the current user directly owns it (n.userpkey == $this->userpkey), or
	 *   (b) it is linked to a project the current user owns. During a
	 *       collaborative upload the controller swaps $this->userpkey to the
	 *       project owner, so case (b) resolves to the collaborator's dataset
	 *       sitting in the owner's project — even though that node's userpkey is
	 *       still the collaborator's.
	 *
	 * Case (b) is what stops insertDataset from creating a parallel
	 * owner-userpkey node on every collaborator upload (the duplicate-datasets
	 * bug). Scoping case (b) to a project OWNED by the current user keeps the
	 * non-collaborative file-sharing fix intact: a same-id dataset living in
	 * some other user's separate project is never matched.
	 *
	 * When several nodes match (an already-corrupted project), the node the
	 * current user directly owns is preferred for a deterministic result.
	 *
	 * @param int $feature_id The dataset ID
	 * @return object|null The dataset data or null if not found
	 */
	private function getDatasetById($feature_id){
		$feature_id = $this->nodeId($feature_id);
		$querystring = "MATCH (n:Dataset) WHERE n.id = $feature_id AND (n.userpkey = $this->userpkey OR (:Project {userpkey: $this->userpkey})-[:HAS_DATASET]->(n)) RETURN n, id(n) as id ORDER BY CASE WHEN n.userpkey = $this->userpkey THEN 0 ELSE 1 END;";
		$records = $this->neodb->query($querystring);

		if(!empty($records)){
			$record = $records[0];
			$project = $record->get("n");
			$properties = $project->values();
			$id = $record->get("id");
			$properties['neoid'] = $id;
			return (object)$properties;
		}

		return null;
	}

	// The stored time of a dataset insertDataset() would update, or null when there is none.
	public function getDatasetTimestamp($feature_id){
		if(!preg_match('/^[0-9]{1,18}$/', $this->idKey($feature_id))) return null;
		$dataset = $this->getDatasetById($this->idKey($feature_id));
		return $dataset ? (int)($dataset->modified_timestamp ?? 0) : null;
	}

	public function getDatasetSpots($feature_id){

		// Owner of the dataset whose spots were returned (the caller, or the
		// project owner on the collaborator path). Read by callers that add
		// owner-keyed data to the output, e.g. the strabosamples_linked key.
		$this->lastDatasetSpotsOwner = null;

		// Dataset ids are numbers; the id comes from the URL and goes into Cypher.
		$feature_id = (int)$feature_id;

		//get the features from neo4j
		$querystring = "match (a:Dataset)-[r:HAS_SPOT]->(s:Spot) where a.userpkey=$this->userpkey and a.id=$feature_id optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";
		$json = $this->getFeatureCollection($querystring);
		if($json != "") $this->lastDatasetSpotsOwner = (int)$this->userpkey;

		if($json == ""){

			// A dataset of a project this person collaborates on. An accepted
			// collaborator may read, a halted (disabled) one too: read-only, as
			// CollaborationAuth::getProjectContext() has it for the project
			// itself. The dataset must hang on the very project of the
			// collaboration; before 2026-11-22 any project of that owner counted
			// in the first look and only enabled rows in the second, so a
			// collaborator asking for a dataset of another project of the same
			// owner (one they were halted on, or never invited to) ran the query
			// with an empty owner pkey: a PHP fatal under HTTP 200.
			$ownerpkey = null;
			$rows = $this->db->get_results("select * from collaborators where collaborator_user_pkey = $this->userpkey and accepted");
			if(is_array($rows)){
				foreach($rows as $row){
					$rowowner = (int)$row->project_owner_user_pkey;
					if($rowowner <= 0 || !ctype_digit((string)$row->strabo_project_id)) continue;
					$rowproject = $row->strabo_project_id;
					$foundid = $this->neodb->get_var("MATCH (p:Project {id: $rowproject, userpkey: $rowowner})-[:HAS_DATASET]->(d:Dataset {id: $feature_id, userpkey: $rowowner}) RETURN p.id");
					if($foundid != ""){
						$ownerpkey = $rowowner;
						break;
					}
				}
			}

			if($ownerpkey !== null){
				$querystring = "match (a:Dataset)-[r:HAS_SPOT]->(s:Spot) where a.userpkey=$ownerpkey and a.id=$feature_id optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";
				$json = $this->getFeatureCollection($querystring);
				if($json != "") $this->lastDatasetSpotsOwner = (int)$ownerpkey;
			}

		}

		return $json;

	}

	public function getPublicDatasetSpots($feature_id){

		// Only a dataset the viewer may read (public project, own, or accepted collaborator),
		// pinned to its owner; anything else matches no spots (2026-10-21, see permittedDatasetsByOwner).
		$datasetstring = "false";
		foreach($this->permittedDatasetsByOwner($feature_id) as $owner => $list){
			$datasetstring = "a.userpkey=".(int)$owner." and a.id=".(int)$list[0];
			break;
		}

		//get the features from neo4j
		$querystring = "match (a:Dataset)-[r:HAS_SPOT]->(s:Spot) where $datasetstring optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";
		$json = $this->getFeatureCollection($querystring);
		return $json;

	}

	public function getDatasetSpotsLabBook($feature_id){

		//get the features from neo4j
		$querystring = "match (a:Dataset)-[r:HAS_SPOT]->(s:Spot) where a.userpkey=$this->userpkey and a.id=$feature_id optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i order by s.id desc;";
		$json = $this->getFeatureCollection($querystring);
		return $json;

	}

	// Strabo Voice Spots (properties.voice_station_id) in a dataset, as
	// spot id (string) => modified_timestamp. DatasetSpotsController uses it
	// so a StraboField upload of an older copy of the dataset can neither
	// delete these Spots nor replace them with an older copy (10-09).
	public function getVoiceSpotTimestamps($dataset_id){
		$dataset_id = (int)$dataset_id;
		$out = array();
		$records = $this->neodb->get_results("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.userpkey=$this->userpkey and d.id=$dataset_id and exists(s.voice_station_id) return s.id as id, s.modified_timestamp as mt;");
		foreach($records as $r){
			$out[(string)$r->value('id')] = (float)$r->value('mt');
		}
		return $out;
	}

	public function getDatasetSpotIds($feature_id){

		//get the features from neo4j
		$querystring = "match (d:Dataset)-[r:HAS_SPOT]->(s:Spot) where d.userpkey=$this->userpkey and d.id=$feature_id optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";
		$json = $this->getFeatureCollection($querystring);
		foreach($json['features'] as $f){
			$outarray[]=$f['properties']['id'];
		}

		return $outarray;

	}

	public function getDatasetRawData($feature_id){
		$feature_id = $this->nodeId($feature_id);

		//get the data from neo4j
		// don't need this, this request comes from my_data page $feature_id = $this->straboIDToID($feature_id);
		$querystring = "match (a:Dataset)-[r:HAS_SPOT]->(b) where a.userpkey=$this->userpkey and a.id=$feature_id return b;";
		$rows = $this->neodb->query($querystring);

		if($rows){
			$featuredata=array();
			foreach($rows as $row){
				$values = $row->get("b")->values();
				$featuredata[]=$values;
			}
		}

		return $featuredata;

	}

	public function newSearchGetDatasetSpotsSearch($geotype = "", $get){

		$type = $get['type'];
		$dsids = $get['dsids'];
		$range = $get['range'];
		$envelope = $get['envelope'];
		$querystring = $get['querystring'];

		if($range == "envelope"){
			//build polygon and make row for search
			// Envelope values reach SQL inside a WKT string: numbers only.
			$parts = array_map('floatval', array_pad(explode(",", (string)$envelope), 4, 0));
			$left = $parts[0];
			$top = $parts[1];
			$right = $parts[2];
			$bottom = $parts[3];

			$polygon = "POLYGON(($left $top, $right $top, $right $bottom, $left $bottom, $left $top))";
			$polygonrow = "and ST_Contains(st_geomfromtext('$polygon'),spot.location) ";
		}

		$searchrows = $this->rowbuilder->buildSearchQueryRows($querystring);

		if($geotype!=""){
			$geotype = strtolower($geotype);
			$searchrows .= "\nand geotype='$geotype'\n";
		}

		$ids = explode(",", $dsids);

		$dsidparts = [];

		foreach($ids as $thisid){
			// Each id is "userpkey-datasetid" or a bare dataset id, straight from the request and
			// interpolated into SQL below: digits only, anything else is skipped.
			if(!preg_match('/^[0-9]{1,20}(-[0-9]{1,20})?$/', trim($thisid))) continue;
			$parts = explode("-", trim($thisid));
			if($parts[1]!=""){
				$partuserpkey = (int)$parts[0];
				$partdatasetid = $parts[1];
				$dsidparts[] = "( dataset.strabo_dataset_id = '$partdatasetid' and dataset.user_pkey = $partuserpkey)";
			}else{
				$partdatasetid = $parts[0];
				$dsidparts[] = "( dataset.strabo_dataset_id = '$partdatasetid' )";
			}

		}

		$dsidparts = count($dsidparts) ? implode(" or ", $dsidparts) : "false";

		$spotsquery = "select
				spot.spotjson,
				users.pkey,
				dataset.strabo_dataset_id,
				st_astext(spot.location) as spotlocation,
				real_world_geometry
				from
				users
				FULL OUTER JOIN project ON users.pkey = project.user_pkey
				FULL OUTER JOIN dataset on project.project_pkey = dataset.project_pkey
				FULL OUTER JOIN spot on dataset.dataset_pkey = spot.dataset_pkey
				FULL OUTER JOIN image on spot.spot_pkey = image.spot_pkey
				FULL OUTER JOIN sample on spot.spot_pkey = sample.spot_pkey
				FULL OUTER JOIN rock_type on spot.spot_pkey = rock_type.spot_pkey
				where
				(
					(project.ispublic = true or project.user_pkey = $this->userpkey)
				) and (

				($dsidparts)

				$polygonrow

				$searchrows
				)
				group by
				spot.spotjson,
				users.pkey,
				dataset.strabo_dataset_id,
				spotlocation,
				real_world_geometry
				order by users.pkey, strabo_dataset_id
				";

		$spotrows = $this->db->get_results($spotsquery);

		$out['type'] = "FeatureCollection";
		$allfeatures = [];

		foreach($spotrows as $sp){
			$decodedspot = (array)json_decode($sp->spotjson,true);
			if(isset($decodedspot['properties'])) $decodedspot['properties'] = $this->withoutSyncMark($decodedspot['properties']);

			$rwg = json_decode($sp->real_world_geometry);
			$decodedspot['original_geometry'] = $rwg;

			$decodedspot['geometry'] = $rwg; //JMA 2022-03-18

			$allfeatures[]=$decodedspot;
		}

		if(count($allfeatures)>0){
			$out['features'] = $allfeatures;
			return $out;
		}else{
			return "";
		}

	}

	// Comma-separated (or array) id list -> "1,2,3" of integers, safe inside a Cypher list.
	// Non-numeric pieces are dropped, so a bad list matches nothing instead of reaching the query.
	public function intIdList($ids){
		$ids = is_array($ids) ? $ids : explode(",", (string)$ids);
		$out = array();
		foreach($ids as $id){
			$id = trim((string)$id);
			if(preg_match('/^[0-9]{1,20}$/', $id)) $out[] = (int)$id;
		}
		return implode(",", array_values(array_unique($out)));
	}

	// Field export / download access (2026-10-21, docs/Export_Access_Fix.md). Download links
	// carry dataset ids and a userpkey in the URL, and the exports trusted that userpkey, so any
	// signed-in account could export another account's private dataset. This keeps the requested
	// datasets the session user may read, with the Export Builder rules
	// (exportjobs/lib/ExportAccess.php): own dataset, accepted collaborator on its project, or
	// public project. Signed out (99999) = public only. Strabo ids repeat across accounts, so each
	// dataset is resolved together with its owner.
	// Returns array(owner userpkey => array(dataset ids)) in request order, own datasets first.
	public function permittedDatasetsByOwner($dsids){
		require_once __DIR__ . "/../exportjobs/lib/ExportAccess.php";
		$ids = $this->intIdList($dsids);
		if($ids == "") return array();
		$me = ((int)$this->userpkey == 99999) ? 0 : (int)$this->userpkey;

		$records = $this->neodb->query("MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset) WHERE d.id in [$ids] AND p.userpkey = d.userpkey RETURN d.id AS dsid, d.userpkey AS owner, p.id AS pid");
		$allowed = array();
		$checked = array();
		foreach($records as $record){
			$owner = (int)$record->get('owner');
			$pid = (string)$record->get('pid');
			$key = $owner."|".$pid;
			if(!isset($checked[$key])) $checked[$key] = ExportAccess::canExport($this->db, $me, $pid, $owner);
			if($checked[$key]) $allowed[$owner][(string)$record->get('dsid')] = true;
		}

		$out = array();
		foreach(explode(",", $ids) as $id){
			foreach($allowed as $owner => $set){
				if(isset($set[$id])) $out[$owner][] = $id;
			}
		}
		if($me > 0 && isset($out[$me])) $out = array($me => $out[$me]) + $out;
		return $out;
	}

	// The dsids / userpkey pair a single-owner export runs with: the session user's own permitted
	// datasets when any were asked for, else the first permitted owner's. Nothing permitted gives
	// dsids "0", which matches no dataset, so each export answers with its usual no-data result and
	// does not reveal whether the ids exist. The URL's userpkey is never used for access: $wanted only
	// says whose copy is meant when the session may read several (the one on the page the link is on).
	public function exportDatasetParams($dsids, $wanted = 0){
		$permitted = $this->permittedDatasetsByOwner($dsids);
		$wanted = (int)$wanted;
		if(isset($permitted[$wanted])) $permitted = array($wanted => $permitted[$wanted]);
		foreach($permitted as $owner => $list){
			return array('userpkey' => (int)$owner, 'dsids' => implode(",", $list));
		}
		return array('userpkey' => (int)$this->userpkey, 'dsids' => "0");
	}

	// The same pair for a whole project (GeoPackage project export): every dataset of the project,
	// run as its owner. Project ids are not unique across accounts, so each owner's project is checked
	// with ExportAccess like the datasets above, the session user's own first. Nothing permitted gives
	// dsids "0" (same no-data answer). $wanted: whose copy is meant, as above.
	public function exportProjectParams($projectid, $wanted = 0){
		require_once __DIR__ . "/../exportjobs/lib/ExportAccess.php";
		$pid = preg_match('/^[0-9]{1,18}$/', (string)$projectid) ? (string)$projectid : "";   // 18 digits: a longer number is "integer is too large" to Neo4j
		$none = array('userpkey' => (int)$this->userpkey, 'dsids' => "0");
		if($pid == "") return $none;
		$me = ((int)$this->userpkey == 99999) ? 0 : (int)$this->userpkey;

		$byOwner = array();
		foreach($this->neodb->query("MATCH (p:Project {id: $pid})-[:HAS_DATASET]->(d:Dataset) WHERE p.userpkey = d.userpkey RETURN p.userpkey AS owner, d.id AS dsid ORDER BY d.id") as $record){
			$byOwner[(int)$record->get('owner')][] = (string)$record->get('dsid');
		}
		if($me > 0 && isset($byOwner[$me])) $byOwner = array($me => $byOwner[$me]) + $byOwner;
		$wanted = (int)$wanted;
		if(isset($byOwner[$wanted])) $byOwner = array($wanted => $byOwner[$wanted]) + $byOwner;
		foreach($byOwner as $owner => $list){
			if(ExportAccess::canExport($this->db, $me, $pid, $owner)){
				return array('userpkey' => (int)$owner, 'dsids' => implode(",", $list));
			}
		}
		return $none;
	}

	// What a download is called: the dataset's name, or the project's when it holds several datasets of
	// one project, with "(2 datasets)" when others with spots are left out. Looked up under the owner, so a viewer of a public project gets a name too.
	// $access = exportDatasetParams() / exportProjectParams(). getDatasetName() then answers with it.
	public $exportName = null;
	public function nameExport(array $access){
		$ids = $this->intIdList($access['dsids']);
		$owner = (int)$access['userpkey'];
		if($ids == "" || $ids == "0") return;
		$datasets = array(); $projects = array();
		foreach($this->neodb->query("MATCH (p:Project {userpkey: $owner})-[:HAS_DATASET]->(d:Dataset {userpkey: $owner}) WHERE d.id in [$ids] RETURN d.name AS name, p.id AS pid, p.desc_project_name AS project") as $r){
			$datasets[] = (string)$r->get('name');
			$projects[(string)$r->get('pid')] = (string)$r->get('project');
		}
		if(count($datasets) == 1) $this->exportName = $datasets[0];
		elseif(count($projects) == 1){
			$this->exportName = reset($projects);
			$pid = key($projects);
			$left = is_numeric($pid) ? (int)$this->neodb->get_var("MATCH (p:Project {id: $pid, userpkey: $owner})-[:HAS_DATASET]->(d:Dataset {userpkey: $owner}) WHERE NOT d.id in [$ids] AND (d)-[:HAS_SPOT]->() RETURN count(d)") : 0;
			if($left > 0) $this->exportName .= " (".count($datasets)." datasets)";
		}
	}

	/**
	 * A spot's properties or a tag without StraboField's sync mark: key `rev`, "device:number+..." and a check
	 * sum, which says what versions the copy is made of. The app needs it on the server; in a download it is noise
	 * (Field Book "Rev", a column in shapefiles). Only a value that looks like the mark is taken off.
	 */
	public function withoutSyncMark($props){
		$rev = is_array($props) ? ($props['rev'] ?? null) : ($props->rev ?? null);
		if(!is_string($rev) || !preg_match('#^[0-9a-z]{4,}:[0-9]+[0-9a-z:+@]*(/[0-9a-f]+)?$#', $rev)) return $props;
		if(is_array($props)){ unset($props['rev']); return $props; }
		$props = clone $props;
		unset($props->rev);
		return $props;
	}

	public function getDatasetSpotsSearch($ingtype=null, $get){

		// dsids and userpkey come straight from request parameters and are interpolated into
		// Cypher below: integers only.
		$dsids = $this->intIdList($get['dsids']);
		$range = $get['range'];
		$envelope = $get['envelope'];
		$getuserpkey = (($get['userpkey'] ?? '') !== '') ? (int)$get['userpkey'] : '';

		// Export Builder (docs/ExportBuilder_Design.md §7.3): optional spot-id
		// restriction so the FIND stage's resolved set drives every generator
		// unchanged. Ids are cast to int per element (never interpolated raw);
		// an explicitly EMPTY list matches nothing. Callers chunk large lists.
		$spotidstring = "";
		if(isset($get['spot_ids'])){
			$sids = is_array($get['spot_ids']) ? $get['spot_ids'] : explode(",", (string)$get['spot_ids']);
			$sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
			$spotidstring = count($sids) ? "and s.id in [".implode(",", $sids)."] " : "and false ";
		}


		if($range=="envelope"){
			$parts = explode(",",$envelope);
			$left = $parts[0]-$offset;
			$top = $parts[1]+$offset;
			$right = $parts[2]+$offset;
			$bottom = $parts[3]-$offset;
			$envelopestring="CALL spatial.bbox('geom',{longitude:$left,latitude:$bottom},{longitude:$right, latitude:$top}) YIELD node as s";
		}

		if($get["hasimage"]=="yes"){
			$imagestring = "match (s)-[:HAS_IMAGE]->(i:Image)";
		}else{
			$imagestring = "optional match (s)-[:HAS_IMAGE]->(i:Image)";
		}

		if($get["hasorientation"]=="yes"){
			$orientationstring = "match (s)-[:HAS_ORIENTATION]->(o:Orientation)";
		}

		if($get["hassample"]=="yes"){
			$samplestring = "match (s)-[:HAS_SAMPLE]->(samp:Sample)";
		}

		if($get["has3dstructure"]=="yes"){
			$_3dstructurestring = "match (s)-[:HAS_3D_STRUCTURE]->(td:_3DStructure)";
		}

		if($get["hasotherfeature"]=="yes"){
			$_3dstructurestring = "match (s)-[:HAS_OTHER_FEATURE]->(hof:OtherFeature)";
		}

		if($getuserpkey!=""){
			$userpkeystring = "and d.userpkey = $getuserpkey ";
		}

		// Export Builder scope groups (design §8.3 merged layouts): an exact
		// per-owner (dataset ids, spot ids) restriction so ONE fetch can span
		// projects of different owners without cross-owner id collisions
		// (Strabo ids are not unique across accounts). When present it
		// replaces the dsids/userpkey/spot_ids singles above.
		$wherestring = "where d.id in [$dsids] $userpkeystring $spotidstring";
		if(!empty($get['scope_groups']) && is_array($get['scope_groups'])){
			$groups = array();
			foreach($get['scope_groups'] as $grp){
				$gu = (int)$grp['userpkey'];
				$gd = array_values(array_unique(array_filter(array_map('intval', (array)$grp['dsids']))));
				if($gu <= 0 || count($gd) == 0) continue;
				$clause = "(d.userpkey = $gu and d.id in [".implode(",", $gd)."]";
				if(isset($grp['spot_ids']) && $grp['spot_ids'] !== null){
					$gs = array_values(array_unique(array_filter(array_map('intval', (array)$grp['spot_ids']))));
					$clause .= count($gs) ? " and s.id in [".implode(",", $gs)."]" : " and false";
				}
				$groups[] = $clause.")";
			}
			$wherestring = count($groups) ? "where (".implode(" or ", $groups).")" : "where false";
		}

		// Export Builder attribution (design §8.3): carry project + dataset
		// context on every feature (proj_id/proj_name/ds_id/ds_name) so merged
		// outputs stay self-describing. Legacy callers never set this and get
		// the byte-identical legacy query below.
		$attribution = !empty($get['attribution']);

		if($attribution){
			$querystring = "
				$envelopestring
				match (d:Dataset)-[r:HAS_SPOT]->(s:Spot) $wherestring
				optional match (p:Project)-[:HAS_DATASET]->(d)
				$imagestring
				$orientationstring
				$samplestring
				$_3dstructurestring
				with s, collect(distinct i) as i, collect(distinct {ds_id: toString(d.id), ds_name: d.name, proj_id: toString(p.id), proj_name: p.desc_project_name}) as ctx
				RETURN s, i, ctx order by s.id;
			";
		}else{
			$querystring = "
				$envelopestring
				match (d:Dataset)-[r:HAS_SPOT]->(s:Spot) $wherestring
				$imagestring
				$orientationstring
				$samplestring
				$_3dstructurestring
				with s, collect(i) as i
				RETURN s,i order by s.id;
			";
		}

		//set a class variable to tell the other functions that this is an arc query.
		$this->isarc = true;

		$json = $this->getFeatureCollection($querystring);
		foreach($json['features'] ?? array() as $k => $f) if(isset($f['properties'])) $json['features'][$k]['properties'] = $this->withoutSyncMark($f['properties']);

		if($ingtype == "point" || $ingtype == "line" || $ingtype == "polygon"){
			$json = $this->stripJSON($json,$ingtype);
		}

		return $json;

	}

	public function bakgetDatasetSpotsSearchShapefile($ingtype=null, $get){

		$dsids = $get['dsids'];
		$range = $get['range'];
		$envelope = $get['envelope'];
		$getuserpkey = $get['userpkey'];

		if($range=="envelope"){
			$parts = explode(",",$envelope);
			$left = $parts[0]-$offset;
			$top = $parts[1]+$offset;
			$right = $parts[2]+$offset;
			$bottom = $parts[3]-$offset;
			$envelopestring="CALL spatial.bbox('geom',{longitude:$left,latitude:$bottom},{longitude:$right, latitude:$top}) YIELD node as s";
		}

		if($get["hasimage"]=="yes"){
			$imagestring = "match (s)-[:HAS_IMAGE]->(i:Image)";
		}else{
			$imagestring = "optional match (s)-[:HAS_IMAGE]->(i:Image)";
		}

		if($get["hasorientation"]=="yes"){
			$orientationstring = "match (s)-[:HAS_ORIENTATION]->(o:Orientation)";
		}

		if($get["hassample"]=="yes"){
			$samplestring = "match (s)-[:HAS_SAMPLE]->(samp:Sample)";
		}

		if($get["has3dstructure"]=="yes"){
			$_3dstructurestring = "match (s)-[:HAS_3D_STRUCTURE]->(td:_3DStructure)";
		}

		if($get["hasotherfeature"]=="yes"){
			$_3dstructurestring = "match (s)-[:HAS_OTHER_FEATURE]->(hof:OtherFeature)";
		}

		if($getuserpkey!=""){
			$userpkeystring = "and d.userpkey = $getuserpkey ";
		}

		$querystring = "
				$envelopestring
				match (d:Dataset)-[r:HAS_SPOT]->(s:Spot) where d.id in [$dsids] $userpkeystring
				$imagestring
				$orientationstring
				$samplestring
				$_3dstructurestring
				with s, collect(i) as i
				RETURN s,i order by s.id;
			";

		//set a class variable to tell the other functions that this is an arc query.
		$this->isarc = true;

		$json = $this->getFeatureCollectionShapefile($querystring);

		if($ingtype == "point" || $ingtype == "line" || $ingtype == "polygon"){
			$json = $this->stripJSON($json,$ingtype);
		}

		return $json;

	}

	public function getDatasetSpotsArc($feature_id, $ingtype=null){

		$feature_id = $this->straboIDToID($feature_id,"Dataset");

		//get all features from neo4j
		$querystring = "match (a:Dataset)-[r:HAS_SPOT]->(s:Spot) where a.userpkey=$this->userpkey and id(a)=$feature_id optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";

		//set a class variable to tell the other functions that this is an arc query.
		$this->isarc = true;

		$json = $this->getFeatureCollection($querystring);

		if($ingtype == "point" || $ingtype == "line" || $ingtype == "polygon"){
			$json = $this->stripJSON($json,$ingtype);
		}

		return $json;

	}

	public function stripJSON($json,$ingtype){
		if($ingtype!=""){
			$ingtype = strtolower($ingtype);
			if($ingtype=="point"){$looking="point";}
			if($ingtype=="line"){$looking="linestring";}
			if($ingtype=="polygon"){$looking="polygon";}

			$newjson['type']="FeatureCollection";

			$x=0;
			foreach($json['features'] as $f){
				$thisgeomtype = strtolower($f['geometry']->type);

				if($looking == "point"){
					if($thisgeomtype=="point" || $thisgeomtype=="multipoint"){
						$newjson['features'][$x]=$f;
						$x++;
					}
				}elseif($thisgeomtype==$looking){
					$newjson['features'][$x]=$f;
					$x++;
				}
			}

			if($x>0){
				return $newjson;
			}else{
				return null;
			}
		}else{
			return $json;
		}

	}

	public function getFields($jsonarray,$prefix=null){

		$jsonarray =  (array) $jsonarray;

		foreach($jsonarray as $key=>$value){

			$reject = array(	"features",
								"properties",
								"images",
								"geometry",
								"title",
								"caption",
								"width",
								"height",
								"annotated",
								"type",
								"coordinates",
								"orientation_data",
								"associated_orientation",
								"image_basemap"
								);

			if(is_string($key)&&!in_array($key,$reject)){

			$fields .= "$key\n";
			}

			if((is_array($value)||is_object($value))){

				if(is_string($key)){
					$showprefix=$key."_";
				}else{
					$showprefix=null;
				}
				$fields .= $this->getFields($value,$showprefix);
			}
		}

		return $fields;

	}

	public function getDatasetFields($feature_id, $ingtype=null){

		if($ingtype == "point"){$extraquery = " and s.wkt =~ '.*POINT.*' ";}
		if($ingtype == "line"){$extraquery = " and s.wkt =~ '.*LINE.*' ";}
		if($ingtype == "polygon"){$extraquery = " and s.wkt =~ '.*POLYGON.*' ";}

		//get the feature from neo4j
		$querystring = "match (d:Dataset)-[r:HAS_SPOT]->(s:Spot) where d.userpkey=$this->userpkey and d.id=$feature_id $extraquery optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";

		$json = $this->getFeatureCollection($querystring);

		$fields=$this->getFields($json);

		$fields = explode("\n",$fields);
		$fields = array_unique($fields);

		$returnfields=array();

		foreach($fields as $f){
			if($f!=""){
				$returnfields[]=$f;
			}
		}

		if(count($returnfields)==0){
			$returnfields=null;
		}

		return $returnfields;

	}

	public function getDatasetProjectName($dataset_id){
		$dataset_id = $this->nodeId($dataset_id);

		$querystring = "match (p:Project)-[r:HAS_DATASET]->(a:Dataset) where a.userpkey=$this->userpkey and a.id=$dataset_id RETURN p.json_description;";

		$des = $this->neodb->get_var($querystring);
		$des = json_decode($des);
		$projectname = $des->project_name;

		return $projectname;

	}

	public function getDatasetName($feature_id){

		if($this->exportName !== null) return $this->exportName;

		$feature_id = (int)$feature_id;
		$querystring = "match (a:Dataset) where a.userpkey=$this->userpkey and a.id=$feature_id RETURN a.name;";

		$datasetname = $this->neodb->get_var($querystring);

		return $datasetname;

	}

	public function getDailyNotesFromDatasetID($dataset_id){

		$dataset_id = (int)$dataset_id;   // a list of datasets: its first one
		$querystring = "match(p:Project)-[HAS_DATASET]->(d:Dataset) where p.userpkey=$this->userpkey and d.id=$dataset_id return p.desc_daily_setup";

		$dailynotes = $this->neodb->get_var($querystring);

		if($dailynotes != ""){
			$dailynotes = json_decode($dailynotes);
		}

		return $dailynotes;
	}

	public function getFeatureCollection($querystring){

		$rows = $this->neodb->get_results($querystring);

		$featuredata = $this->recordsToFeatureData($rows);

		$count=count($rows);

		if($count > 0){

			$data['type']="FeatureCollection";

			$x=0;

			foreach($featuredata as $fd){

				$imagedata=$fd->row[1];
				$fd=$fd->row[0];

				$data['features'][$x]=$this->singleSpotJSONFromFeatureData($fd,$imagedata);

				$x++;
			}

			return $data;

		}else{

		}

	}

	public function bakgetFeatureCollectionShapefile($querystring){

		$rows = $this->neodb->get_results($querystring);

		$featuredata = $this->recordsToFeatureData($rows);

		$count=count($rows);

		if($count > 0){

			$data['type']="FeatureCollection";

			$x=0;

			foreach($featuredata as $fd){

				$imagedata=$fd->row[1];
				$fd=$fd->row[0];

				$data['features'][$x]=$this->singleSpotJSONFromFeatureDataShapefile($fd,$imagedata);

				$x++;
			}

			return $data;

		}else{

		}

	}

	public function getPGFeatureCollection($querystring){ //additional stuff

		$rows = $this->neodb->get_results($querystring);

		$featuredata = $this->recordsToFeatureData($rows);

		$count=count($rows);

		if($count > 0){

			$data['type']="FeatureCollection";

			$x=0;

			foreach($featuredata as $fd){

				$imagedata=$fd->row[1];
				$fd=$fd->row[0];

				$data['features'][$x]=$this->singleSpotPGJSONFromFeatureData($fd,$imagedata);

				$x++;
			}

			return $data;

		}else{

		}

	}

	public function recordsToFeatureData($records){

		if(!empty($records)){

			foreach($records as $record){
				unset($res);
				$res = new stdClass();
				unset($row);
				unset($imagearray);
				$s=$record->get("s");
				$s=$s->values();
				$row[0]=(object)$s;
				$images=$record->get("i");
				if(!empty($images)){
					foreach($images as $i){
						$i=(object)$i->values();
						$imagearray[]=$i;
					}
				}
				$row[1]=$imagearray;
				// Export Builder attribution context (getDatasetSpotsSearch attribution mode):
				// stamp project/dataset columns onto the spot object so every
				// property-dumping generator carries them.
				if(method_exists($record, 'hasValue') && $record->hasValue("ctx")){
					$ctx = $record->get("ctx");
					if(is_array($ctx) && !empty($ctx)){
						$c0 = $ctx[0];
						foreach(array('proj_id','proj_name','ds_id','ds_name') as $ck){
							$cv = is_array($c0) ? (isset($c0[$ck]) ? $c0[$ck] : null) : (is_object($c0) && isset($c0->$ck) ? $c0->$ck : null);
							$row[0]->$ck = ($cv === null) ? "" : (string)$cv;
						}
					}
				}
				$res->row=$row;
				$results[]=$res;
			}

			return $results;

		}else{

			return null;

		}

	}

	public function fixBasemaps($featuredata){//this function turns pixel coordinates into real-world coordinates

		$newfeaturedata = $featuredata;

		$x=0;
		foreach($featuredata as $fd){

			$id = $fd->row[0]->id;
			$origwkt = $fd->row[0]->wkt;
			$newfeaturedata[$x]->row[0]->origwkt=$origwkt;
			$wkt = $this->fixWKT($featuredata,$id);
			$newfeaturedata[$x]->row[0]->wkt=$wkt;

		$x++;
		}

		return $newfeaturedata;
	}

	public function fixWKT($featuredata,$id,$imageid){

		if($id!=""){//look for imageid
			foreach($featuredata as $fd){
				$image_basemap = $fd->row[0]->image_basemap;
				$thisid = $fd->row[0]->id;
				if($thisid==$id){
					if($image_basemap!=""){
						$wkt = $this->fixWKT($featuredata,null,$image_basemap);
					}else{
						$wkt = $fd->row[0]->wkt;
					}
				}
			}
		}elseif($imageid!=""){ //look for image

			foreach($featuredata as $fd){
				$image_basemap = $fd->row[0]->image_basemap;
				$thisid = $fd->row[0]->id;

				$images = $fd->row[1];
				foreach($images as $i){
					$thisimageid = $i->id;
					if($thisimageid==$imageid){
						if($image_basemap!=""){
							$wkt = $this->fixWKT($featuredata,null,$image_basemap);
						}else{
							$wkt = $fd->row[0]->wkt;
						}
					}
				}
			}

		}

		return $wkt;

	}

	public function fixIncomingBasemaps($featuredata){//this function turns pixel coordinates into real-world coordinates

		$newfeaturedata = $featuredata;

		$x=0;
		foreach($featuredata as $fd){

			$id = $fd->properties->id;

			$hasgeometry="yes";

			//use geoPHP to get WKT
			$mygeojson=$fd->geometry;
			$mygeojson=trim(json_encode($mygeojson));

			try {
				$mywkt=geoPHP::load($mygeojson,"json");
				$wkt = $mywkt->out('wkt');
				$newfeaturedata[$x]->properties->wkt=$wkt;
				$newfeaturedata[$x]->properties->origwkt=$wkt;
			} catch (Exception $e) {
				$hasgeometry="no";
			}

		$x++;
		}

		$x=0;
		foreach($newfeaturedata as $fd){

			$wkt=$fd->properties->wkt;

			$id = $fd->properties->id;

			if($wkt!=""){
				$fixedwkt = $this->fixIncomingWKT($newfeaturedata,$id);
				$newfeaturedata[$x]->properties->wkt=$fixedwkt;
			}
			$x++;
		}

		return $newfeaturedata;
	}

	public function fixIncomingWKT($featuredata,$id,$imageid=""){

		if($id!=""){//look for imageid

			foreach($featuredata as $fd){
				$image_basemap = $fd->properties->image_basemap;
				$thisid = $fd->properties->id;
				if($thisid==$id){
					if($image_basemap!=""){
						$wkt = $this->fixIncomingWKT($featuredata,null,$image_basemap);
					}else{
						$wkt = $fd->properties->wkt;
					}
				}
			}

		}elseif($imageid!=""){ //look for image

			foreach($featuredata as $fd){
				$image_basemap = $fd->properties->image_basemap;
				$thisid = $fd->properties->id;

				$images = $fd->properties->images;
				if($images!=""){
					foreach($images as $i){

						if($i->straboid!=""){
							$thisimageid = $i->straboid;
						}else{
							$thisimageid = $i->id;
						}

						if($thisimageid==$imageid){
							if($image_basemap!=""){
								$wkt = $this->fixIncomingWKT($featuredata,null,$image_basemap);
							}else{
								$wkt = $fd->properties->wkt;
							}
						}
					}
				}
			}

		}

		return $wkt;

	}

	//recursively gets real-world coordinates from pixel-coordinates for a single spot
	//relies on graph db to get image basemaps and spots
	public function fixSpotCoordinates($imageid){
		$imageid = $this->nodeId($imageid);

		$querystring = "match (s:Spot)-[HAS_IMAGE]->(i:Image) where s.userpkey=$this->userpkey and i.id=$imageid return s;";
		$spot = $this->neodb->getNode($querystring);

		$image_basemap = $spot['image_basemap'];
		$wkt = $spot['wkt'];

		if($image_basemap==""){
			return $wkt;
		}else{
			return $this->fixSpotCoordinates($image_basemap);
		}

	}

	public function findSpotInDataset($dataset_id,$spot_id){
		$dataset_id = $this->nodeId($dataset_id);
		$spot_id = $this->nodeId($spot_id);

		$querystring = "match (a:Dataset)-[r:CONTAINS]->(b:Spot) where a.userpkey=$this->userpkey and a.id=$dataset_id and b.id=$spot_id return count(*);";
		$body = $this->neodb->query($querystring);

		$count = $body->results[0]->data[0]->row[0];

		if($count == 0){
			return false;
		}else{
			return true;
		}

	}

	/**
	 * Replace a spot's geometry and nothing else (GeoPackage round trip, docs/GeoPackage/
	 * GeoPackage_RoundTrip_Design.md 7.3): wkt and origwkt, the legacy bbox when the spot has one,
	 * and modified_timestamp, so a StraboField upload of an older copy does not overwrite it.
	 * insertSpot is not used: its update path rebuilds every relationship of the spot from the
	 * incoming JSON. The geometry type must not change (geometrytype / gtype are kept).
	 * Runs as $this->userpkey (the project owner). Returns true when the spot was written.
	 */
	public function updateSpotGeometry($spotid, $geometry, $timestamp){
		$spotid = (int)$spotid;
		try {
			$g = geoPHP::load(json_encode($geometry), "json");
		} catch (Exception $e) {
			return false;
		}
		if(!$g || $spotid <= 0) return false;
		$wkt = $g->out('wkt');
		if(!preg_match('/^[A-Z]+ ?\([0-9eE+\-., ()]+\)$/', $wkt)) return false;
		$b = $g->getBBox();
		$bbox = "[".(float)$b['minx'].",".(float)$b['miny'].",".(float)$b['maxx'].",".(float)$b['maxy']."]";
		$timestamp = (int)$timestamp;
		$count = $this->neodb->get_var("MATCH (s:Spot {id: $spotid}) WHERE s.userpkey = $this->userpkey SET s.wkt = '$wkt', s.origwkt = '$wkt', s.modified_timestamp = $timestamp, s.bbox = CASE WHEN exists(s.bbox) THEN $bbox ELSE null END RETURN count(s)");
		return (int)$count > 0;
	}

	public function addSpotToDataset($datasetid,$to,$relationshiptype="HAS_SPOT"){

		$spotstarttime = microtime(true);
		
		//echo "userpkey: $this->userpkey\n";
		
		//echo "to: $to";

		$datasetid = $this->straboIDToID($datasetid,"Dataset");
		
		//echo "datasetid: $datasetid\n";
		
		$id = $this->straboIDToID($to,"Spot");
		
		//echo "id: $id\n"; //not getting set

		$totalspottime = microtime(true)-$spotstarttime;

		//exit();
		
		$self = $this->neodb->addRelationship($datasetid,$id,$relationshiptype,"Dataset","Spot");

		return $self;
	}

	public function removeSpotFromDataset($spotid){
		$spotid = $this->nodeId($spotid);
		$this->neodb->query("match (d:Dataset)-[r:HAS_SPOT]->(s:Spot) where s.userpkey=$this->userpkey and s.id=$spotid delete r;");
	}

	public function straboIDToID($id,$type,$userpkey=""){
		$id = $this->nodeId($id);

		if($userpkey == "") $userpkey = $this->userpkey;
		$querystring = "match (a:$type) where a.userpkey=$userpkey and a.id=$id return id(a);";
		
		//echo "$querystring\n";
		
		$id = $this->neodb->get_var($querystring);
		return $id;
	}

	public function deleteDatasetReltationships($feature_id){
		$feature_id = $this->nodeId($feature_id);
		$projectid=$this->neodb->get_var("match (p:Project)-[HAS_DATASET]->(d:Dataset) where d.id=$feature_id return p.id");
		$this->deleteProjectReltationships($projectid);
	}

	public function deleteProjectReltationships($feature_id){
		$feature_id = $this->nodeId($feature_id);
		$this->neodb->query("match ()-[r:IS_RELATED_TO {projectid:$feature_id,userpkey:$this->userpkey}]-() delete r;");
		$this->neodb->query("match ()-[rr:IS_TAGGED {projectid:$feature_id,userpkey:$this->userpkey}]-() delete rr;");
	}

	public function deleteDatasetSpots($feature_id){
		$feature_id = $this->nodeId($feature_id);

		// Mirror sample removal BEFORE the bulk Neo4j delete (spots still
		// exist). Only the DELETE-verb actions reach this; the bulk-upload
		// path uses per-spot deleteSingleSpot, so re-uploads are unaffected.
		require_once __DIR__ . '/lib/sample_sync.php';
		field_sample_sync_remove_dataset($this->db, $this->neodb, $feature_id, $this->userpkey);

		// StraboSearch live-sync (§5.3): pre-delete spot enumeration + index drop.
		require_once __DIR__ . '/lib/search_sync.php';
		field_search_sync_remove_dataset($this->db, $this->neodb, $feature_id, $this->userpkey);

		$this->neodb->query("optional match ()-[r:IS_RELATED_TO {datasetid:$feature_id,userpkey:$this->userpkey}]-(), ()-[rr:IS_TAGGED {datasetid:$feature_id,userpkey:$this->userpkey}]-() delete r,rr;");
		$feature_id = (int)$feature_id;
		$this->deleteSpotsInBatches("match (d:Dataset)-[:HAS_SPOT]->(sp:Spot) where d.userpkey=$this->userpkey and d.id=$feature_id");

		$this->neodb->query("match (d:Dataset {id:$feature_id,userpkey:$this->userpkey})-[dr:HAS_SPOT]->(sp:Spot)
							optional match (ds:Dataset)-[dsetr:HAS_SPOT]->(sp)
							optional match (spat)-[orrr:RTREE_REFERENCE]->(sp)
							optional match (sp)-[hir:HAS_IMAGE]->(img:Image)
							optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)
							optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)-[aor:HAS_ASSOCIATED_ORIENTATION]->(ao:Orientation)
							optional match (sp)-[rur:HAS_ROCK_UNIT]->(ru:RockUnit)
							optional match (sp)-[htr:HAS_TRACE]->(trace:Trace)
							optional match (sp)-[sr:HAS_SAMPLE]->(s:Sample)
							optional match (sp)-[ofr:HAS_OTHER_FEATURE]->(of:OtherFeature)
							optional match (sp)-[tdr:HAS_3D_STRUCTURE]->(td:_3DStructure)
							optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)
							optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)-[rr:HAS_RELATIONSHIP]->(r:Relationship)
							delete aor,ao,or,o,rur,ru,htr,trace,sr,s,ofr,of,tdr,td,rr,r,ir,i,hir,img,orrr,dsetr,sp");

	}

	public function generateRandomString($length = 10) {
		$characters = 'abcdefghijklmnopqrstuvwxyz';
		$charactersLength = strlen($characters);
		$randomString = '';
		for ($i = 0; $i < $length; $i++) {
			$randomString .= $characters[random_int(0, $charactersLength - 1)];
		}
		return $randomString;
	}

	/**
	 * Get image info - supports direct ownership and collaborative access
	 *
	 * @param int $image_id Image ID to retrieve
	 * @return stdClass Image info including filename, dimensions, etc.
	 */
	public function getImageInfo($image_id){
		$image_id = $this->nodeId($image_id);

		// First try direct ownership
		$querystring = "MATCH (n:Image) WHERE n.id = $image_id and n.userpkey = $this->userpkey RETURN n limit 1;";
		$featuredata = $this->neodb->getNode($querystring);

		// If not found as owner, check if user has access via collaboration
		if(empty($featuredata) || empty($featuredata)){
			// Find image through project hierarchy and check collaboration access
			$querystring = "
				MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(n:Image)
				WHERE n.id = $image_id
				RETURN n, p.id as projectId, p.userpkey as ownerPkey
				LIMIT 1
			";
			$result = $this->neodb->getNode($querystring);

			if(!empty($result) && isset($result['projectId'])){
				// Check if user is collaborator on this project
				$collab = $this->db->get_row_prepared(
					"SELECT * FROM collaborators
					 WHERE strabo_project_id = $1
					 AND project_owner_user_pkey = $2
					 AND collaborator_user_pkey = $3
					 AND accepted = true AND disabled = false",
					array($result['projectId'], $result['ownerPkey'], $this->userpkey)
				);

				if($collab){
					$featuredata = $result;
				}
			}
		}

		$data = new stdClass();
		$data->count = count($featuredata ?? array());
		$data->filename = isset($featuredata["filename"]) ? $featuredata["filename"] : "";
		$data->origfilename = isset($featuredata["origfilename"]) ? $featuredata["origfilename"] : "";
		$data->extension = $data->origfilename != "" ? end(explode(".", $data->origfilename)) : "";
		$data->width = isset($featuredata["width"]) ? $featuredata["width"] : "";
		$data->height = isset($featuredata["height"]) ? $featuredata["height"] : "";

		return $data;
	}

	/**
	 * Delete image - supports direct ownership and collaborative deletion
	 *
	 * Deletion is allowed if:
	 * 1. User directly owns the image (userpkey == current user), OR
	 * 2. User is the project owner (image is in their project), OR
	 * 3. User is a collaborator who uploaded the image (created_by == current user)
	 *
	 * @param int $image_id Image ID to delete
	 * @return bool True if deletion was performed
	 */
	public function deleteImage($image_id){
		$image_id = $this->nodeId($image_id);

		// First try direct ownership
		$querystring = "MATCH (n:Image) WHERE n.id = $image_id AND n.userpkey = $this->userpkey
						OPTIONAL MATCH (a:Spot)-[b:HAS_IMAGE]-(n) DELETE b,n;";
		$this->neodb->query($querystring);

		// Check if image still exists (wasn't deleted)
		$stillExists = $this->neodb->get_var("MATCH (n:Image) WHERE n.id = $image_id RETURN count(n);");

		if($stillExists == 0){
			// StraboSearch live-sync (§5.3): direct-ownership delete succeeded.
			require_once __DIR__ . '/lib/search_sync.php';
			field_search_sync_remove_image($this->db, $image_id, $this->userpkey);
		}

		if($stillExists > 0){
			// Try collaborative deletion - find image and check permissions
			$imageInfo = $this->neodb->getNode("
				MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(n:Image)
				WHERE n.id = $image_id
				RETURN n, p.id as projectId, p.userpkey as ownerPkey, n.created_by as createdBy
				LIMIT 1
			");

			if(!empty($imageInfo) && isset($imageInfo['projectId'])){
				$canDelete = false;

				// Check if user is the project owner
				if($imageInfo['ownerPkey'] == $this->userpkey){
					$canDelete = true;
				} else {
					// Check if user is a collaborator who created this image
					$collab = $this->db->get_row_prepared(
						"SELECT * FROM collaborators
						 WHERE strabo_project_id = $1
						 AND project_owner_user_pkey = $2
						 AND collaborator_user_pkey = $3
						 AND accepted = true AND disabled = false",
						array($imageInfo['projectId'], $imageInfo['ownerPkey'], $this->userpkey)
					);

					if($collab && isset($imageInfo['createdBy']) && $imageInfo['createdBy'] == $this->userpkey){
						$canDelete = true;
					}
				}

				if($canDelete){
					$querystring = "MATCH (n:Image) WHERE n.id = $image_id
									OPTIONAL MATCH (a:Spot)-[b:HAS_IMAGE]-(n) DELETE b,n;";
					$this->neodb->query($querystring);
					// StraboSearch live-sync (§5.3): collaborative delete —
					// the indexed image_userpkey is the project owner's, not
					// the session collaborator's.
					require_once __DIR__ . '/lib/search_sync.php';
					field_search_sync_remove_image($this->db, $image_id, $imageInfo['ownerPkey']);
					return true;
				}
			}
			return false;
		}

		return true;
	}

	/**
	 * For an image upload by a collaborator: the project owner's Image node with this id that a spot in
	 * the collaborative project links to, when the uploader may edit the dataset holding that spot (the
	 * same rule the spot upload used to store it). Returns array('neoid', 'owner') or null.
	 */
	private function collabImageNodeForUpload($id){
		$id = (int)$id;
		$me = (int)$this->userpkey;
		$rows = $this->neodb->get_results("MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(:Spot)-[:HAS_IMAGE]->(i:Image)
			WHERE i.id = $id AND i.userpkey <> $me AND i.userpkey = p.userpkey
			RETURN DISTINCT id(i) AS neoid, p.id AS pid, p.userpkey AS ppk, d.created_by AS dcb, i.filename AS filename");
		if(!$rows) return null;

		require_once(__DIR__ . '/services/CollaborationAuth.php');
		require_once(__DIR__ . '/services/ProjectGuests.php');
		$auth = new CollaborationAuth($this->db, $this->neodb);
		foreach($rows as $r){
			$ppk = (int)$r->get('ppk');
			$context = $auth->getProjectContext($me, (string)$r->get('pid'));
			if((int)$context->effectiveOwner !== $ppk) continue;
			$dcb = $r->get('dcb') ? (int)$r->get('dcb') : $ppk;
			// (Or a photo still without its file, sent by somebody who was a guest here: ProjectGuests::mayFillPhoto.)
			if($auth->canEditDataset($context, $dcb) || ((string)$r->get('filename') === '' && ProjectGuests::mayFillPhoto($this->db, $context, (string)$r->get('pid'), $me))){
				return array('neoid' => $r->get('neoid'), 'owner' => $ppk);
			}
		}
		return null;
	}

	public function insertImage($post,$file){

		$imagefilename = $file['name'];
		$imagefiletype = $file['type'];
		$imagefiletmp_name = $file['tmp_name'];
		$imagefilesize = $file['size'];

		/*
		*******************************************************
		calculate sha1 hash for file comparison
		the strabospot app is unable to track file name, so we
		use sha1 hash to check for image existence
		** deprecated, but leaving in. JMA 02/23/2016
		*******************************************************
		*/
		// An upload that arrives without its file (no image_file part, or one PHP refused for its
		// size) has no path: sha1_file("") throws on PHP 8, a 500 where "No image file provided" was meant.
		if($imagefiletmp_name == "" || !is_file($imagefiletmp_name)){
			$imagefiletmp_name = "";
		}
		$imagesha1 = $imagefiletmp_name != "" ? sha1_file($imagefiletmp_name) : "";

		$error="";

		$id=(int)$post['id'];
		$modified_timestamp = $post['modified_timestamp'] ?? "";
		// A number, as the apps have it in a spot's image (a form sends text).
		if(preg_match('/^[0-9]{1,18}$/', (string)$modified_timestamp)) $modified_timestamp = (int)$modified_timestamp;

		if($imagefiletmp_name==""){
			$error.="No image file provided. ";
		}

		if(empty($id)){
			$error.="ID must be provided. ";
		}

		if(isset($request->url_elements[2])) {

			//error here
			// do nothing, this is not a supported action
			header("Bad Request", true, 400);
			$data["Error"] = $request->url_elements[3]." not supported.";

		}elseif($error!=""){

			//error here
			header("Bad Request", true, 400);
			$data["Error"] = $error;

		}else{

			//********************************************************************
			// check to see if image already exists
			//********************************************************************
			$imageowner = $this->userpkey;
			if($id!=""){
				$querystring = "MATCH (n:Image) WHERE n.id=$id and n.userpkey = $this->userpkey RETURN id(n);";
				$neoid = $this->neodb->get_var($querystring);

				// Collaborative project: the spot upload (which comes first) stored this image under the
				// project owner with no file yet. Fill that node instead of the uploader's own, which no
				// spot links to (the owner never saw the photo and verifyImages kept answering "missing",
				// so the app uploaded it again and again; Jessica 2026-11-05).
				$ownlinked = false;
				if($neoid!=""){
					$ownlinked = $this->neodb->get_var("MATCH (n:Image)<-[:HAS_IMAGE]-(:Spot) WHERE id(n)=$neoid RETURN count(n);") > 0;
				}
				if(!$ownlinked){
					$collab = $this->collabImageNodeForUpload($id);
					if($collab){
						$neoid = $collab['neoid'];
						$imageowner = $collab['owner'];
					}
				}
			}else{
				$neoid="";
			}

			if($neoid!=""){

				$querystring = "MATCH (n:Image) WHERE id(n)=$neoid RETURN n;";
				$body = $this->neodb->getNode($querystring);

				$filename = $body["filename"];

				// Optional: the time of the file this upload replaces, as the sender
				// last got it. Another file came in between: nothing is saved.
				$expected = $this->expectedTimestamp((object)$post);
				if($expected !== null && $filename != "" && (int)($body["modified_timestamp"] ?? 0) !== $expected){
					return array('Error' => "Image $id was changed on the server since.", 'code' => 'changed',
						'id' => $id, 'modified_timestamp' => (int)($body["modified_timestamp"] ?? 0));
				}

				if($filename==""){
					$filename = $this->db->get_var("SELECT nextval('image_seq');");
				}

				unset($injson);

				foreach($body as $key=>$value){
					if($value != ""){
						$injson[$key] = $value;
					}
				}

				$injson['filename'] = $filename;
				$injson['origfilename'] = $imagefilename;
				$injson['userpkey']=$imageowner;
				// Preserve existing created_by or set to current user if not set
				if(!isset($injson['created_by'])){
					$injson['created_by']=$this->userpkey;
				}
				$injson['imagesha1']=$imagesha1;
				$injson['id']=$id;
				$injson['modified_timestamp']=$modified_timestamp;

				$injson = json_encode($injson);

				$self = $this->neodb->updateNode($neoid,$injson,"Image");

				//********************************************************************
				// Now move image to folder
				//********************************************************************
				//move_uploaded_file ( $imagefiletmp_name , "/srv/app/www/dbimages/$filename" );
				copy ( $imagefiletmp_name , "/srv/app/www/dbimages/$filename" );

				// StraboSearch live-sync (§5.3): re-index via the parent spot
				// (image metadata + has_images ride the spot touch).
				require_once __DIR__ . '/lib/search_sync.php';
				field_search_sync_touch_image($this->db, $this->neodb, $id, $imageowner);

				header("Image updated", true, 201);
				$data['self']="https://strabospot.org/db/image/$id";
				$data['id']=$id;
				$data['filename']=$filename;

			}else{

				//image doesn't exist, create new image here
				//********************************************************************
				// OK, save image
				//********************************************************************
				$image_id = $this->db->get_var("SELECT nextval('image_seq');");

				$newfilename = $image_id;

				unset($injson);

				$injson['filename'] = $newfilename;
				$injson['origfilename'] = $imagefilename;
				$injson['userpkey']=$this->userpkey;
				$injson['created_by']=$this->userpkey; // Track original uploader
				$injson['imagesha1']=$imagesha1;
				$injson['id']=$id;
				$injson['modified_timestamp']=$modified_timestamp;

				$imagefiletype=explode("/",$imagefiletype);
				$imagefiletype=$imagefiletype[1];

				$injson=json_encode($injson);

				//********************************************************************
				// OK, we have some JSON formed and ready for Neo4j.
				// Let's POST to the REST API to create a node
				//********************************************************************

				$imageid = $this->neodb->createNode($injson,"Image");

				//********************************************************************
				// Now move image to folder
				//********************************************************************
				move_uploaded_file ( $imagefiletmp_name , "/srv/app/www/dbimages/$newfilename" );

				// StraboSearch live-sync (§5.3): index via the parent spot if
				// one is linked; a spot-less image is unservable (§5.5) and
				// stays out of the index until its spot upload links it.
				require_once __DIR__ . '/lib/search_sync.php';
				field_search_sync_touch_image($this->db, $this->neodb, $id, $this->userpkey);

				header("Image created", true, 201);
				$data['self']="https://strabospot.org/db/image/$id";
				$data['id']=$id;
				$data['filename']=$newfilename;

			}

		}

		return $data;

	}

	public function getMyDatasets(){

		//get the feature from neo4j
		$querystring = "MATCH (d:Dataset) WHERE d.userpkey = $this->userpkey RETURN d;";
		$rows = $this->neodb->get_results($querystring);

		$count=count($rows);

		if($count > 0){

			$x=0;

			foreach($rows as $fd){

				$fd=$fd->get("d");
				$fd=(object)$fd->values();

				foreach($fd as $key=>$value){
					if($key!="userpkey" && $key!="datecreated"){
						$data['datasets'][$x][$key]=$value;
					}
				}

				$data['datasets'][$x]['self']="https://strabospot.org/db/dataset/".$data['datasets'][$x]['id'];

				$x++;
			}

		}

		return $data;

	}


	public function getCollaborationProjects(){

		$out = [];
		$collabrows = $this->db->get_results("select * from collaborators where collaborator_user_pkey = $this->userpkey and disabled is FALSE and accepted");
		foreach($collabrows as $crow){
			$outrow = new stdClass();
			$outrow->collaboration = $crow;

			$orig_user_pkey = $crow->project_owner_user_pkey;
			$project_id = $crow->strabo_project_id;

			$projectrows = $this->neodb->get_results("match (p:Project {userpkey:$orig_user_pkey, id:$project_id}) optional match (p)-[HAS_DATASET]->(d:Dataset) optional match (d)-[HAS_SPOT]->(s:Spot) with p,d,count(s) as count with p,collect ({d:d,count:count}) as d return p,d order by p.uploaddate desc;");
			$project = $projectrows[0];

			$outrow->project = $project;
			
			if($project != null) $out[] = $outrow;
		}

		if(count($out) == 0) $out = "";

		return $out;
	}


	public function getMyProjects(){ //order by p.uploaddate desc


		$x=0;

		// Track owner pkey per project index for batch lookup after both loops
		$ownerPkeys = array();
		$ownerByIdx = array();

		require_once(__DIR__ . '/services/CollaborationAuth.php');
		$collabAuth = new CollaborationAuth($this->db, $this->neodb);

		$collabs = $this->getCollaborationProjects();
		
/*
stdClass Object
(
    [pkey] => 37
    [strabo_project_id] => 17646969651556
    [project_owner_user_pkey] => 8988
    [collaborator_user_pkey] => 3
    [collaboration_level] => edit
    [accepted] => t
    [created_date] => 2025-12-03 10:06:48.619087-05
    [accepted_date] => 2025-12-05 16:15:15.945546-05
    [uuid] => 7f9a5783-94b0-45ea-a996-b0f163f5d309
    [disabled] => f
)
*/
		
		foreach($collabs as $d){
			
			$cdata = $d->collaboration;

			$row = $d->project;

			$fd=$row->get("p");
			$fd=(object)$fd->values();

			$upload_date = $fd->uploaddate;
			$upload_date = date('m/d/Y',$upload_date);

			$name=$fd->desc_project_name;
			$id=$fd->id;

			$projecttype = $fd->projecttype;

			$bigjson = $fd->jsonstring;
			$bigjson = json_decode($bigjson);

			$modified_timestamp = $bigjson->modified_timestamp;
			$date = $bigjson->date;

			if($modified_timestamp!=""){
			}

			if($date!=""){
			}

			$data['projects'][$x]['projecttype']=$projecttype;
			$data['projects'][$x]['name']=$name;
			$data['projects'][$x]['self']="https://strabospot.org/db/project/$id";
			$data['projects'][$x]['id']=$id;

			$data['projects'][$x]['date']= $fd->date;

			$mod = substr($fd->modified_timestamp, 0, 10)."";

			$mod = $fd->modified_timestamp;

			$data['projects'][$x]['modified_timestamp'] = (int) $mod;

			if($cdata->collaboration_level == "edit"){
				$data['projects'][$x]['isReadOnly'] = FALSE;
			}else{
				$data['projects'][$x]['isReadOnly'] = TRUE;
			}

			$data['projects'][$x]['isOwner'] = FALSE;

			$ownerPkey = $fd->userpkey;
			if($ownerPkey !== null && $ownerPkey !== ""){
				$ownerPkeys[$ownerPkey] = true;
				$ownerByIdx[$x] = $ownerPkey;

				$status = $collabAuth->getCollaborationStatus((string)$id, (int)$ownerPkey);
				$data['projects'][$x]['isCollaborativeProject'] = $status['isCollaborative'];
				if($status['isCollaborative']){
					$data['projects'][$x]['isCollaborationHalted'] = $status['isHalted'];
				}
			}

			$x++;

		}


		//get the feature from neo4j
		$querystring = "MATCH (n:Project) WHERE n.userpkey = $this->userpkey RETURN n order by n.uploaddate desc;";
		$rows = $this->neodb->get_results($querystring);

		$count=count($rows);

		if($count > 0){

			

			foreach($rows as $row){

				$fd=$row->get("n");
				$fd=(object)$fd->values();

				$upload_date = $fd->uploaddate;
				$upload_date = date('m/d/Y',$upload_date);

				$name=$fd->desc_project_name;
				$id=$fd->id;

				$projecttype = $fd->projecttype;

				$bigjson = $fd->jsonstring;
				$bigjson = json_decode($bigjson);

				$modified_timestamp = $bigjson->modified_timestamp;
				$date = $bigjson->date;

				if($modified_timestamp!=""){
				}

				if($date!=""){
				}

				$data['projects'][$x]['projecttype']=$projecttype;
				$data['projects'][$x]['name']=$name;
				$data['projects'][$x]['self']="https://strabospot.org/db/project/$id";
				$data['projects'][$x]['id']=$id;

				$data['projects'][$x]['date']= $fd->date;

				$mod = substr($fd->modified_timestamp, 0, 10)."";

				$mod = $fd->modified_timestamp;

				$data['projects'][$x]['modified_timestamp'] = (int) $mod;

				$data['projects'][$x]['isOwner'] = TRUE;
				$data['projects'][$x]['isReadOnly'] = FALSE;

				$ownerPkey = $fd->userpkey;
				if($ownerPkey !== null && $ownerPkey !== ""){
					$ownerPkeys[$ownerPkey] = true;
					$ownerByIdx[$x] = $ownerPkey;
				}

				$status = $collabAuth->getCollaborationStatus((string)$id, (int)$this->userpkey); //race condition?
				$data['projects'][$x]['isCollaborativeProject'] = $status['isCollaborative'];
				if($status['isCollaborative']){
					$data['projects'][$x]['isCollaborationHalted'] = $status['isHalted'];
				}

				$x++;
			}

		}

		// Batch lookup owner names and emails from PostgreSQL
		if(count($ownerPkeys) > 0){
			$ownerInfo = array();
			foreach(array_keys($ownerPkeys) as $pkey){
				$user = $this->db->get_row_prepared("SELECT pkey, firstname, lastname, email FROM users WHERE pkey = $1", array($pkey));
				if($user){
					$ownerInfo[$pkey] = array(
						'name' => trim($user->firstname . ' ' . $user->lastname),
						'email' => $user->email,
						'userpkey' => $user->pkey
					);
				}
			}

			foreach($ownerByIdx as $idx => $pkey){
				if(isset($ownerInfo[$pkey])){
					$data['projects'][$idx]['owner_name'] = $ownerInfo[$pkey]['name'];
					$data['projects'][$idx]['owner_email'] = $ownerInfo[$pkey]['email'];
					$data['projects'][$idx]['owner_straboUserId'] = $ownerInfo[$pkey]['userpkey'];
				}
			}
		}

		return $data;

	}

	public function getMacroJWT(){

		$data = new stdClass();

		$jwt = $this->db->get_var("select macrostrat_token from users where pkey = $this->userpkey");

		if($jwt != ""){
			$data->token = $jwt;
		}else{
			$data->Error = "No Macrostrat JWT found.";
		}

		return $data;

	}

	public function insertMacroJWT($injson){

		$data = new stdClass();

		$upload = json_decode($injson);

		if($upload->token != ""){
			//Todo: Validate token before storing. (Once we have an endpoint for testing)

			$token = pg_escape_string($upload->token);

			if( preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/', $token) ){

				$this->db->query("update users set macrostrat_token = '$token' where pkey = $this->userpkey");
				$data = $upload;

			}else{
				//Invalid JWT
				$data->Error = "Invalid token provided.";
			}

		}else{
			$data->Error = "No token provided.";
		}

		return $data;

	}

	public function deleteMacroJWT(){

		$this->db->query("update users set macrostrat_token = null where pkey = $this->userpkey");

	}

	public function getProfile(){

		//get the feature from neo4j
		$querystring = "MATCH (u:User) WHERE u.userpkey = $this->userpkey optional match (u)-[r:HAS_PROFILE]->(p:Profile) RETURN u,p;";
		$row = $this->neodb->getRecord($querystring);

		$data = new stdClass();

		if($row != null){

			$u=$row->get("u")->values();

			$data->name=$u["firstname"]." ".$u["lastname"];

			foreach($u as $key=>$value){

				if(	$key != "userpkey" &&
					$key != "datecreated" &&
					$key != "firstname" &&
					$key != "lastname" &&
					$key != "profiletype" &&
					$key != "profileimage" &&
					$key != "id"
					){

					$data->{$key}=$value;

				}

			}

			if($row->get("p")!=""){
				$p=$row->get("p")->values();
				foreach($p as $key=>$value){

					if(	$key != "userpkey" &&
						$key != "datecreated" &&
						$key != "firstname" &&
						$key != "lastname" &&
						$key != "profiletype"
						){

						$data->{$key}=$value;

					}
				}
			}

		}

		$data->straboUserId = $u['userpkey'];

		$pgrow = $this->db->get_row("select orcid_token from users where pkey = $this->userpkey");

		$orcidtoken = $this->db->get_var("select orcid_token from users where pkey = $this->userpkey");

		$orcidtoken = $pgrow->orcid_token;

		if($orcidtoken != "" && $orcidtoken != "null"){
			$data->orcidToken = $orcidtoken;
		}

		$orcidcode = $pgrow->orcid_code;

		if($orcidcode != "" && $orcidcode != "null"){
			$data->orcidCode = $orcidcode;
		}

		return $data;

	}

	public function deleteProfile(){

		$querystring = "MATCH (u:User)-[r:HAS_PROFILE]->(p:Profile) WHERE u.userpkey = $this->userpkey delete r,p;";
		$this->neodb->query($querystring);

	}

	public function insertProfile($injson){

		$upload = json_decode($injson);

		//delete profile first
		$querystring = "match (u:User)-[r:HAS_PROFILE]->(p:Profile) where u.userpkey=$this->userpkey  DELETE r,p;";
		$this->neodb->query($querystring);

		//put in profile
		// The one upload value read below. Upload keys never become variables (2026-10-21).
		$strabousername = $upload->strabousername ?? null;

		//********************************************************************
		//need to add some error checking here
		//********************************************************************

		unset($injson);

		$newupload['name']=$strabousername;

		foreach($upload as $key=>$value){
			if($key!="id" && $key!="featureid" && $key!="self"){
				if(is_array($value)){
					$value=json_encode($value);
				}
				$injson[$key]=$value;
				$newupload[$key]=$value;
			}
		}

		unset($upload->id);
		unset($upload->featureid);
		unset($upload->self);

		$injson['userpkey']=$this->userpkey;

		$datecreated=time();

		$injson['datecreated']=$datecreated;

		$injson['profiletype']="app";

		$injson=json_encode($injson);

		//********************************************************************
		// OK, we have some JSON formed and ready for Neo4j.
		// Let's POST to the REST API to create a node
		//********************************************************************

		$profileid = $this->neodb->createNode($injson,"Profile");

		$userid = $this->neodb->get_var("match (u:User) where u.userpkey=$this->userpkey return id(u)");

		$this->neodb->addRelationship($userid, $profileid, "HAS_PROFILE","User","Profile");

		$data=$upload;

		return $data;

	}

	public function getProfileImageName(){

		$imagename = $this->neodb->get_var("match (a:User) where a.userpkey = $this->userpkey return a.profileimage");

		return $imagename;

	}

	public function deleteProfileImage(){

		$filename=$this->neodb->get_var("match (a:User) where a.userpkey = $this->userpkey return a.profileimage");

		if($filename!=""){

			unlink("profileimages/$filename");

			//delete image here
			$this->neodb->get_var("match (a:User) where a.userpkey = $this->userpkey remove a.profileimage");

		}

	}

	public function deleteUserAccount(){
		$this->neodb->query("match (p:Project {userpkey:$this->userpkey}) set p.public = false;");
		$this->db->query("update project set ispublic = false where user_pkey = $this->userpkey");
		$this->db->query("update micro_projectmetadata set ispublic = false where userpkey = $this->userpkey");
		$this->db->query("update users set active = false, deleted = true where pkey = $this->userpkey");

		// StraboSearch live-sync (§5.3): the ACL-relevant flip — every index
		// row of this user's Field + Micro projects goes private immediately
		// (public search must not keep serving a deleted account's data).
		require_once __DIR__ . '/lib/search_sync.php';
		StraboSearchSync::touchProjectMeta($this->db, 'field', null, $this->userpkey, null, false);
		StraboSearchSync::touchProjectMeta($this->db, 'micro', null, $this->userpkey, null, false);
	}

	public function insertProfileImage($post,$file){

		$imagefilename = $file['name'];
		$imagefiletype = $file['type'];
		$imagefiletmp_name = $file['tmp_name'];
		$imagefilesize = $file['size'];
		// Saved under the web root: only ever as a picture, whatever the upload is called.
		$extension = strtolower(pathinfo((string)$imagefilename, PATHINFO_EXTENSION));
		if(!in_array($extension, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'tif', 'tiff', 'bmp'), true)) $extension = 'jpg';

		$error="";

		$feature_id=(int)$post['feature_id'];
		$image_type=$post['image_type'];

		if($imagefiletmp_name==""){
			$error.="No image file provided. ";
		}

		if($error!=""){

			//error here
			$data["Error"] = $error;

		}else{

			//*******************************************************************
			// OK, save image
			//*******************************************************************

			//first, delete image if it exists
			$filename=$this->neodb->get_var("match (a:User) where a.userpkey = $this->userpkey return a.profileimage");

			if($filename!=""){

				if(file_exists("profileimages/$filename")){
					unlink("profileimages/$filename");
				}
			}

			$image_id = rand(11111111,99999999);

			$newfilename = $image_id.".".$extension;

			move_uploaded_file ( $imagefiletmp_name , "/srv/app/www/profileimages/$newfilename" );

			//update db here
			$filename=$this->neodb->query("match (a:User) where a.userpkey = $this->userpkey set a.profileimage='$newfilename'");

		}

		return $data;

	}

	public function projectExists($projectid){
		$projectid = $this->nodeId($projectid);
		$count = $this->neodb->get_var("match (p:Project {id:$projectid,userpkey:$this->userpkey}) return count(p)");
		if($count>0){
			return true;
		}else{
			return false;
		}
	}

	public function deleteProject($project_id){
		$project_id = $this->nodeId($project_id);

		//********************************************************************
		// check for feature with userid and id
		//********************************************************************

		//first, create version
		if($this->projectExists($project_id)){
			$this->createVersion($project_id);
		}

		// A spot that also sits in a dataset of ANOTHER project stays there:
		// only its links to this project's datasets go (see deleteSingleDataset).
		if(preg_match('/^\d+$/', (string)$project_id)){
			$this->neodb->query("match (p:Project)-[:HAS_DATASET]-(d:Dataset)-[r:HAS_SPOT]->(sp:Spot)<-[:HAS_SPOT]-(o:Dataset) where p.userpkey=$this->userpkey and p.id=$project_id and not (p)-[:HAS_DATASET]-(o) delete r");
		}

		// Mirror sample removal into strabosamples.* BEFORE the bulk Neo4j
		// delete so the project's mirrored samples aren't orphaned. Also
		// covers version-restore (switchVersion deletes via this path before
		// re-inserting the snapshot's spots).
		require_once __DIR__ . '/lib/sample_sync.php';
		field_sample_sync_remove_project($this->db, $this->neodb, $project_id, $this->userpkey);

		// StraboSearch live-sync (§5.3): drop the project's whole Field index
		// slice (spots + images + hosted sample fan-out rows).
		require_once __DIR__ . '/lib/search_sync.php';
		field_search_sync_remove_project($this->db, $project_id, $this->userpkey);

		//then, delete images;
		$rows=$this->neodb->query("match (p:Project)
						where p.userpkey=$this->userpkey and p.id=$project_id
						MATCH (p)-[hdr:HAS_DATASET]-(d)
						match (d)-[dsetr:HAS_SPOT]->(sp:Spot)
						match (sp)-[hir:HAS_IMAGE]->(img:Image)
						return img;

						");

		if(!empty($rows)){
			foreach($rows as $row){
				$image=$row->get("img");
				$image=(object)$image->values();
				$filename=$image->filename;
				//unlink("/srv/app/www/dbimages/$filename");
			}
		}

		//now, delete nodes and relationships
		// try this instead maybe? MATCH (p:Project {id:14725081177733})-[*0..]->(x) DETACH DELETE x,p

		$this->neodb->query("match ()-[r:IS_RELATED_TO {projectid:$project_id,userpkey:$this->userpkey}]-() delete r;");

		$this->neodb->query("match ()-[rr:IS_TAGGED {projectid:$project_id,userpkey:$this->userpkey}]-() delete rr;");

		$this->deleteSpotsInBatches("match (p:Project)-[:HAS_DATASET]-(d)-[:HAS_SPOT]->(sp:Spot) where p.userpkey=$this->userpkey and p.id=".(int)$project_id);

		$this->neodb->query("match (p:Project)
						where p.userpkey=$this->userpkey and p.id=$project_id
						optional match (u)-[ur:HAS_PROJECT]->(p)
						optional match (p)-[pr]->(pof:Relationship)
						optional match (p)-[prr]->(pru:RockUnit)
						optional match (p)-[rt]->(t:Tag)
						OPTIONAL MATCH (p)-[hdr:HAS_DATASET]-(d)
						optional match (d)-[dsetr:HAS_SPOT]->(sp:Spot)
						optional match (spat)-[orrr:RTREE_REFERENCE]->(sp)
						optional match (sp)-[hir:HAS_IMAGE]->(img:Image)
						optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)
						optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)-[aor:HAS_ASSOCIATED_ORIENTATION]->(ao:Orientation)
						optional match (sp)-[rur:HAS_ROCK_UNIT]->(ru:RockUnit)
						optional match (sp)-[htr:HAS_TRACE]->(trace:Trace)
						optional match (sp)-[sr:HAS_SAMPLE]->(s:Sample)
						optional match (sp)-[ofr:HAS_OTHER_FEATURE]->(of:OtherFeature)
						optional match (sp)-[tdr:HAS_3D_STRUCTURE]->(td:_3DStructure)
						optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)
						optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)-[rr:HAS_RELATIONSHIP]->(r:Relationship)
						delete rr,r,ir,i,tdr,td,ofr,of,sr,s,htr,trace,rur,ru,aor,ao,or,o,hir,img,orrr,dsetr,sp,hdr,d,rt,t,prr,pru,pr,pof,ur,p

						");
		$this->deletePGProject($project_id);

	}

public function combineSpots($spotlist1, $spotlist2){
	$outIds = [];

	foreach($spotlist1 as $spot){
		if(!in_array($spot, $outIds)){
			$outIds[] = $spot;
		}
	}

	foreach($spotlist2 as $spot){
		if(!in_array($spot, $outIds)){
			$outIds[] = $spot;
		}
	}

	return $outIds;
}

public function replaceSpots($id, $inSpots, $inGroup){
	$outGroup = [];
	foreach($inGroup as $g){
		if($g->id == $id){
			$g->spots = $inSpots;
		}
		$outGroup[] = $g;
	}

	return $outGroup;
}

public function tagInGroup($id, $group){
	foreach($group as $g){
		if($g->id == $id){
			return $g;
		}
	}

	return "";
}

public function combineTags($group1, $group2){

	//$this->combineTags($incomingTags, $existingTags);

	$outGroup = [];

	foreach($group1 as $g){
		$existingTag = $this->tagInGroup($g->id, $outGroup);
		if($existingTag != ""){
			//combine with existing
			$newSpots = $this->combineSpots($existingTag->spots, $g->spots);
			$outGroup = $this->replaceSpots($g->id, $newSpots, $outGroup);
		}else{
			$outGroup[] = $g;
		}
	}

	foreach($group2 as $g){
		$existingTag = $this->tagInGroup($g->id, $outGroup);
		if($existingTag != ""){
			//combine with existing
			$newSpots = $this->combineSpots($existingTag->spots, $g->spots);
			$outGroup = $this->replaceSpots($g->id, $newSpots, $outGroup);
		}else{
			$outGroup[] = $g;
		}
	}

	return $outGroup;
}

public function getSpotName($id){
		$id = $this->nodeId($id);
	$spotname = $this->neodb->get_var("match (s:Spot) where s.id = $id and s.userpkey = $this->userpkey return s.name;");
	return $spotname;
}








	public function combineNormalProject($injson){ //Accepts JSON and combines incoming project tags with project in server and returns JSON string with combined based on incoming.

		$injson = json_decode($injson);

		$project_id = $injson->id;

		if($injson->tags != ""){
			$in_tags = $injson->tags;
		}else{
			$in_tags = [];
		}

		$ex_project = $this->getProject($project_id);

		if($ex_project->tags != ""){
			$out_tags = $ex_project->tags;
		}else{
			$out_tags = [];
		}

		// Tags (geologic units etc.) are UNIONED with the server copy by
		// default, for every project. One account on several devices (a
		// phone + an iPad, or a field group sharing iPads) has no collaborator
		// rows, so the server cannot tell it from a true solo user; replacing
		// the list let each device's upload wipe the units the other devices
		// created (GSA field trip report 2026-10-15, Wesdome 2026-08-28).
		// Cost of the union: a unit deleted in the app, or a Spot removed from
		// a unit, comes back on the next upload until tag tombstones exist
		// (docs/GeologicUnits_TagDeletion_Proposal.md).
		//
		// Rollback switch: define('FIELD_SOLO_TAG_REPLACE', true) in
		// config.inc.php restores the 2026-08-16 behavior: projects with no
		// collaborator rows REPLACE their tag list with the upload (deletions
		// and spot removals stick), except projects flagged for union in
		// project_merge_prefs (admin_merge_prefs.php).
		$tags_present = isset($injson->tags) && is_array($injson->tags);
		$replace_tags = false;

		$solo_replace = defined('FIELD_SOLO_TAG_REPLACE') && FIELD_SOLO_TAG_REPLACE === true;
		$use_replace = false;

		if($solo_replace && $tags_present){
			$collabcount = (int)$this->db->get_var_prepared(
				"select count(*) from collaborators where strabo_project_id = $1 and project_owner_user_pkey = $2",
				array((string)$project_id, $this->userpkey));

			$force_union = false;
			if($collabcount == 0){
				$force_union = (int)$this->db->get_var_prepared(
					"select count(*) from project_merge_prefs where strabo_project_id = $1 and project_owner_user_pkey = $2 and union_tags = true",
					array((string)$project_id, $this->userpkey)) > 0;
			}

			$use_replace = ($collabcount == 0 && !$force_union);
		}

		if($use_replace){
			// Solo project: incoming snapshot replaces the server copy.
			// An explicit empty list means "all tags deleted" and must
			// clear the stored copy; an ABSENT tags field (partial upload)
			// keeps the server copy via the union path below.
			$out_tags = $in_tags;
			$replace_tags = true;
		}else{

			$ex_tag_ids = [];
			foreach($out_tags as $o){
				$ex_tag_ids[] = $o->id;
			}

			foreach($in_tags as $in_tag){

				if(in_array($in_tag->id, $ex_tag_ids)){
					// Tag exists on both sides: the incoming object wins so
					// property edits (color, name) propagate, matching
					// combineCollaborativeProject; server-only spot ids are
					// unioned in so stale devices cannot strip memberships.
					foreach($out_tags as $key=>$o){
						if($o->id == $in_tag->id){
							$merged_spots = isset($in_tag->spots) && is_array($in_tag->spots) ? $in_tag->spots : [];
							if(isset($o->spots) && is_array($o->spots)){
								foreach($o->spots as $sp){
									if(!in_array($sp, $merged_spots)){
										$merged_spots[] = $sp;
									}
								}
							}
							$in_tag->spots = $merged_spots;
							$out_tags[$key] = $in_tag;
						}
					}
				}else{
					$out_tags[] = $in_tag;
				}

			}
		}



		unset($injson->tags);

		if(!empty($out_tags)){
			$injson->tags = $out_tags;
		}else if($replace_tags){
			// Deleting the LAST tag must still reach storage: an empty array
			// json-encodes to "[]", which insertProject writes through
			// (unset tags would silently keep the stale server json_tags).
			$injson->tags = [];
		}

		//tags done, now reports!!

		$injson->reports = $this->mergeReports(
			$injson->reports,
			$ex_project->reports,
			$this->userpkey,
			$this->userpkey
		);

		

		$in_template_types = [];
		foreach($injson->templates as $key=>$value){
			if($key != "useMeasurementTemplates" && $key != "measurementTemplates" && $key != "activeMeasurementTemplates"){
				$in_template_types[] = $key;
			}
		}

		foreach($ex_project->templates as $key=>$value){
			if($key != "useMeasurementTemplates" && $key != "measurementTemplates" && $key != "activeMeasurementTemplates"){
				if(!in_array($key, $in_template_types)){
					//Doesn't exist, just add to incoming
					$injson->templates->$key = $value;
				}else{
					//Exists, so we need to combine isInUse, templates, active
					$injson->templates->$key->isInUse = $ex_project->templates->$key->isInUse;

					//Now combine "templates" and "active"
					$this_in_temp_ids = [];
					foreach($injson->templates->$key->templates as $t){
						$this_in_temp_ids[] = $t->id;
					}

					foreach($ex_project->templates->$key->templates as $t){
						if(!in_array($t->id, $this_in_temp_ids)){
							$injson->templates->$key->templates[] = $t;
						}
					}

					$this_in_act_ids = [];
					foreach($injson->templates->$key->active as $t){
						$this_in_act_ids[] = $t->id;
					}

					foreach($ex_project->templates->$key->active as $t){
						if(!in_array($t->id, $this_in_act_ids)){
							$injson->templates->$key->active[] = $t;
						}
					}
				}
			}
		}

		

		if($injson->templates->useMeasurementTemplates == ""){
			if($ex_project->templates->useMeasurementTemplates != ""){
				$injson->templates->useMeasurementTemplates = $ex_project->templates->useMeasurementTemplates;
			}
		}

		$in_mtemp_ids = [];
		foreach($injson->templates->measurementTemplates as $t){
			$in_mtemp_ids[] = $t->id;
		}

		foreach($ex_project->templates->measurementTemplates as $mtemp){
			if(!in_array($mtemp->id, $in_mtemp_ids)){
				$injson->templates->measurementTemplates[] = $mtemp;
			}
		}

		$in_acttemp_ids = [];
		foreach($injson->templates->activeMeasurementTemplates as $t){
			$in_acttemp_ids[] = $t->id;
		}

		foreach($ex_project->templates->activeMeasurementTemplates as $mtemp){
			if(!in_array($mtemp->id, $in_acttemp_ids)){
				$injson->templates->activeMeasurementTemplates[] = $mtemp;
			}
		}

		// Memos and tags deleted on purpose stay deleted (field_deletions).
		$this->dropDeletedItems($injson, $this->userpkey);

		$outproject = json_encode($injson, JSON_PRETTY_PRINT);

		return $outproject;

	}



	public function combineCollaborativeProject($injson, $collabuserpkey, $uploader_pkey = null){ //Accepts JSON and combines incoming project tags with project in server and returns JSON string with combined based on server (only changes tags). $uploader_pkey identifies the actual uploader for per-report ownership checks; falls back to $this->userpkey for callers that haven't swapped it.

		$ex_project = json_decode($injson);
		
		//Just flipflop $injson and $ex_project from above.
		$injson = json_decode($injson);
		$project_id = $injson->id;
		
		$injson = $this->getProject($project_id, $collabuserpkey);

		$project_id = $injson->id;

		if($injson->tags != ""){
			$in_tags = $injson->tags;
		}else{
			$in_tags = [];
		}

		if($ex_project->tags != ""){
			$out_tags = $ex_project->tags;
		}else{
			$out_tags = [];
		}

		$ex_tag_ids = [];
		foreach($out_tags as $o){
			$ex_tag_ids[] = $o->id;
		}

		foreach($in_tags as $in_tag){

			if(in_array($in_tag->id, $ex_tag_ids)){
				//combine spots
				foreach($out_tags as $o){
					if($o->id == $in_tag->id){
						foreach($in_tag->spots as $sp){
							if(!in_array($sp, $o->spots ?? array())){
								$o->spots[] = $sp;
							}
						}
					}
				}
			}else{
				$out_tags[] = $in_tag;
			}

		}

		unset($injson->tags);

		if(count($out_tags) > 0){
			$injson->tags = $out_tags;
		}

		//tags done, now reports!!
		// In this function $ex_project is the incoming upload and $injson is the server copy.

		// Controllers swap $this->userpkey to the project owner before calling
		// insertProject. Use the explicit $uploader_pkey when provided so the
		// per-report ownership check sees the real uploader, not the owner.
		$effective_uploader = $uploader_pkey ?? $this->userpkey;
		$injson->reports = $this->mergeReports(
			$ex_project->reports,
			$injson->reports,
			$effective_uploader,
			$collabuserpkey
		);

		

		$in_template_types = [];
		foreach($injson->templates as $key=>$value){
			if($key != "useMeasurementTemplates" && $key != "measurementTemplates" && $key != "activeMeasurementTemplates"){
				$in_template_types[] = $key;
			}
		}

		foreach($ex_project->templates as $key=>$value){
			if($key != "useMeasurementTemplates" && $key != "measurementTemplates" && $key != "activeMeasurementTemplates"){
				if(!in_array($key, $in_template_types)){
					//Doesn't exist, just add to incoming
					$injson->templates->$key = $value;
				}else{
					//Exists, so we need to combine isInUse, templates, active
					$injson->templates->$key->isInUse = $ex_project->templates->$key->isInUse;

					//Now combine "templates" and "active"
					$this_in_temp_ids = [];
					foreach($injson->templates->$key->templates as $t){
						$this_in_temp_ids[] = $t->id;
					}

					foreach($ex_project->templates->$key->templates as $t){
						if(!in_array($t->id, $this_in_temp_ids)){
							$injson->templates->$key->templates[] = $t;
						}
					}

					$this_in_act_ids = [];
					foreach($injson->templates->$key->active as $t){
						$this_in_act_ids[] = $t->id;
					}

					foreach($ex_project->templates->$key->active as $t){
						if(!in_array($t->id, $this_in_act_ids)){
							$injson->templates->$key->active[] = $t;
						}
					}
				}
			}
		}

		

		if($injson->templates->useMeasurementTemplates == ""){
			if($ex_project->templates->useMeasurementTemplates != ""){
				$injson->templates->useMeasurementTemplates = $ex_project->templates->useMeasurementTemplates;
			}
		}

		$in_mtemp_ids = [];
		foreach($injson->templates->measurementTemplates as $t){
			$in_mtemp_ids[] = $t->id;
		}

		foreach($ex_project->templates->measurementTemplates as $mtemp){
			if(!in_array($mtemp->id, $in_mtemp_ids)){
				$injson->templates->measurementTemplates[] = $mtemp;
			}
		}

		$in_acttemp_ids = [];
		foreach($injson->templates->activeMeasurementTemplates as $t){
			$in_acttemp_ids[] = $t->id;
		}

		foreach($ex_project->templates->activeMeasurementTemplates as $mtemp){
			if(!in_array($mtemp->id, $in_acttemp_ids)){
				$injson->templates->activeMeasurementTemplates[] = $mtemp;
			}
		}

		// Memos and tags deleted on purpose stay deleted (field_deletions).
		$this->dropDeletedItems($injson, $collabuserpkey);

		$outproject = json_encode($injson, JSON_PRETTY_PRINT);

		return $outproject;

	}

	// Explicit deletes of memos (reports), tags and spots (sql/field_deletions.sql).
	// The merges above keep every item an upload leaves out, so an omission
	// never deletes; a client that deleted an item records it through
	// POST /db/projectDeletions/{id}. Returns ['report' => [id => deleted_at],
	// 'tag' => [...], 'tag_spot' => ["tagid/spotid" => ...], 'spot' => [...]]
	// with string ids. A spot delete is honored by the dataset upload
	// (DatasetSpotsController): an older copy of the spot is not taken again.
	// Without the table there are no known deletes (the query only warns).
	public function getFieldDeletions($project_id, $owner_pkey){
		$out = ['report' => [], 'tag' => [], 'tag_spot' => [], 'spot' => [], 'template' => [], 'dataset' => []];
		$rows = $this->db->get_results_prepared(
			"SELECT item_type, item_id, deleted_at FROM field_deletions WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2",
			array((string)$project_id, (int)$owner_pkey));
		foreach(($rows ?: []) as $row){
			if(isset($out[$row->item_type])){
				$out[$row->item_type][(string)$row->item_id] = (int)$row->deleted_at;
			}
		}
		return $out;
	}

	// The datasets of a project that hold a spot, as [dataset id => pkey of
	// the dataset's maker] (the project owner for a dataset with no maker).
	// Empty when the spot is not in the project. Ids must be digits.
	public function getSpotDatasetMakers($project_id, $spot_id, $owner_pkey){
		$out = [];
		if(!preg_match('/^[0-9]{1,20}$/', (string)$project_id) || !preg_match('/^[0-9]{1,18}$/', (string)$spot_id)) return $out;
		$owner_pkey = (int)$owner_pkey;
		$records = $this->neodb->get_results("match (p:Project {userpkey:$owner_pkey})-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot) where p.id = $project_id and s.id = $spot_id return d.id as id, d.created_by as cb");
		foreach(($records ?: []) as $r){
			$cb = $r->value('cb');
			$id = $r->value('id');
			$out[is_float($id) ? sprintf('%.0f', $id) : (string)$id] = $cb ? (int)$cb : $owner_pkey;
		}
		return $out;
	}

	// Forgets deletes the client has undone (a spot put back into a unit, say).
	// $items: list of ['type' => ..., 'id' => ...].
	public function clearFieldDeletions($project_id, $owner_pkey, $items){
		foreach($items as $item){
			$this->db->prepare_query(
				"DELETE FROM field_deletions WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND item_type = $3 AND item_id = $4",
				array((string)$project_id, (int)$owner_pkey, $item['type'], (string)$item['id']));
		}
	}

	// An id as text, the way field_deletions keeps it (a long id can be a float).
	public function idKey($id){
		return is_float($id) ? sprintf('%.0f', $id) : (string)$id;
	}

	// Forgets the recorded deletes of everything a saved version holds
	// (switchVersion). $project: the version's project, $datasets: its datasets
	// with their spots under versionspots.
	private function forgetDeletesOfVersion($project, $datasets, $owner_pkey){
		$del = $this->getFieldDeletions($project->id, $owner_pkey);
		$has = array('dataset' => array(), 'spot' => array(), 'tag' => array(), 'tag_spot' => array(), 'report' => array(), 'template' => array());
		foreach($datasets as $d){
			if(isset($d->id)) $has['dataset'][$this->idKey($d->id)] = true;
			foreach(($d->versionspots->features ?? array()) as $s){
				if(isset($s->properties->id)) $has['spot'][$this->idKey($s->properties->id)] = true;
			}
		}
		foreach((isset($project->reports) && is_array($project->reports) ? $project->reports : array()) as $r){
			if(isset($r->id)) $has['report'][$this->idKey($r->id)] = true;
		}
		foreach((isset($project->tags) && is_array($project->tags) ? $project->tags : array()) as $t){
			if(!isset($t->id)) continue;
			$tid = $this->idKey($t->id);
			$has['tag'][$tid] = true;
			foreach((isset($t->spots) && is_array($t->spots) ? $t->spots : array()) as $sp){
				$has['tag_spot'][$tid.'/'.$this->idKey($sp)] = true;
			}
		}
		foreach((isset($project->templates) && is_object($project->templates) ? get_object_vars($project->templates) : array()) as $kind){
			// Measurement templates are flat lists, every other kind {templates, active, isInUse}.
			$lists = is_array($kind) ? array($kind) : (is_object($kind) ? array($kind->templates ?? null, $kind->active ?? null) : array());
			foreach($lists as $list){
				foreach((is_array($list) ? $list : array()) as $t){
					if(isset($t->id)) $has['template'][$this->idKey($t->id)] = true;
				}
			}
		}
		$forget = array();
		foreach($del as $type => $items){
			foreach($items as $id => $at){
				if(isset($has[$type][(string)$id])) $forget[] = array('type' => $type, 'id' => (string)$id);
			}
		}
		$this->clearFieldDeletions($project->id, $owner_pkey, $forget);
	}

	// Records deletes for a project and returns how many were new or changed.
	// $items: list of ['type' => 'report'|'tag'|'tag_spot'|'spot', 'id' => ..., 'deleted_at' => ms].
	public function recordFieldDeletions($project_id, $owner_pkey, $deleted_by_pkey, $items){
		$count = 0;
		foreach($items as $item){
			$this->db->prepare_query(
				"INSERT INTO field_deletions (strabo_project_id, project_owner_user_pkey, item_type, item_id, deleted_at, deleted_by_user_pkey)
				 VALUES ($1, $2, $3, $4, $5, $6)
				 ON CONFLICT (strabo_project_id, project_owner_user_pkey, item_type, item_id)
				 DO UPDATE SET deleted_at = GREATEST(field_deletions.deleted_at, EXCLUDED.deleted_at), deleted_by_user_pkey = EXCLUDED.deleted_by_user_pkey, recorded_at = now()",
				array((string)$project_id, (int)$owner_pkey, $item['type'], (string)$item['id'], (int)$item['deleted_at'], (int)$deleted_by_pkey));
			$count++;
		}
		return $count;
	}

	// Spot delete marks (sql/spot_delete_marks.sql): which versions a spot
	// delete stands on, for clients with nearby sharing. Advice only: nothing
	// is deleted because of a mark. Returns [spot id => mark]; none without
	// the table (the query only warns).
	public function getSpotDeleteMarks($project_id, $owner_pkey){
		$out = [];
		$rows = $this->db->get_results_prepared(
			"SELECT spot_id, mark FROM spot_delete_marks WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2",
			array((string)$project_id, (int)$owner_pkey));
		foreach(($rows ?: []) as $row){
			$out[(string)$row->spot_id] = (string)$row->mark;
		}
		return $out;
	}

	// The recorded delete of a dataset that a copy sent by $uploader falls under,
	// as (object)[project, owner, deleted_at], or null. With $project_id only that
	// project's; without (POST /db/dataset names none) those of the uploader's own
	// projects and of the projects they collaborate on, the newest delete.
	public function findDatasetDelete($dataset_id, $uploader_pkey, $project_id = null, $owner_pkey = null){
		$id = $this->idKey($dataset_id);
		if($project_id !== null){
			$row = $this->db->get_row_prepared(
				"SELECT strabo_project_id AS project, project_owner_user_pkey AS owner, deleted_at FROM field_deletions
				 WHERE item_type = 'dataset' AND item_id = $1 AND strabo_project_id = $2 AND project_owner_user_pkey = $3",
				array($id, (string)$project_id, (int)$owner_pkey));
		}else{
			$row = $this->db->get_row_prepared(
				"SELECT f.strabo_project_id AS project, f.project_owner_user_pkey AS owner, f.deleted_at FROM field_deletions f
				 WHERE f.item_type = 'dataset' AND f.item_id = $1 AND (f.project_owner_user_pkey = $2 OR EXISTS (
					SELECT 1 FROM collaborators c WHERE c.strabo_project_id = f.strabo_project_id
					AND c.project_owner_user_pkey = f.project_owner_user_pkey AND c.collaborator_user_pkey = $2 AND c.accepted = true))
				 ORDER BY f.deleted_at DESC LIMIT 1",
				array($id, (int)$uploader_pkey));
		}
		if(!$row || $row->project == "") return null;
		return (object)array('project' => (string)$row->project, 'owner' => (int)$row->owner, 'deleted_at' => (int)$row->deleted_at);
	}

	// The optional expected_modified_timestamp of an uploaded record: its
	// modified_timestamp as the sender last got it from the server. Null when it
	// is not sent (every app version from before 2026-12-22).
	public function expectedTimestamp($record){
		$t = is_object($record) && isset($record->expected_modified_timestamp) ? $record->expected_modified_timestamp : null;
		return is_numeric($t) && $t > 0 ? (int)$t : null;
	}

	// Newest modified_timestamp taken from a sender that uses
	// expected_modified_timestamp: a day from now (a wrong clock beyond that).
	public function isFarFuture($timestamp){
		return (float)$timestamp > (microtime(true) + 86400) * 1000;
	}

	/**
	 * Saves the project of an upload, after checking the optional expected_modified_timestamp.
	 *
	 * Without it, and with a whole project, this is insertProject() as before. With it the
	 * compare and the save are one step (the lock insertProject uses): when the stored project
	 * has another time, nothing is saved. A short project (id and modified_timestamp only) never
	 * replaces the stored one; its time is taken when it is newer.
	 *
	 * $this->userpkey must be the project's owner.
	 *
	 * @return array ['data' => what insertProject answered] or ['refused' => entry for the reply]
	 */
	public function saveProjectChecked($project, $isCollaborativeEdit, $ownerPkey, $uploaderPkey, $makeVersion = false){
		$expected = $this->expectedTimestamp($project);
		$short = true;
		foreach($project as $key => $value){
			if(!in_array($key, array('id', 'modified_timestamp', 'expected_modified_timestamp'), true)) $short = false;
		}
		if($expected === null && !$short){
			if($makeVersion) $this->createVersion($project->id);
			$data = $this->insertProject(json_encode($project), null, $isCollaborativeEdit, $ownerPkey, $uploaderPkey);
			return array('data' => $this->hideOthersMemos($data, $uploaderPkey, $ownerPkey));
		}

		$id = (int)$project->id;
		$ownerPkey = (int)$ownerPkey;
		$sent = (int)($project->modified_timestamp ?? 0);
		$this->lockUpload('project', $id, $ownerPkey);
		$found = $this->neodb->getNode("match (p:Project) where p.id = $id and p.userpkey = $ownerPkey return p");
		$stored = (int)($found['modified_timestamp'] ?? 0);

		$code = '';
		if($expected !== null){
			if(!$found) $code = 'missing';
			elseif($stored !== $expected) $code = 'changed';
			elseif($this->isFarFuture($sent)) $code = 'future';
		}
		if($code !== ''){
			$out = array('type' => 'project', 'id' => $id, 'code' => $code, 'modified_timestamp' => $found ? $stored : null);
			if($found){
				$out['project'] = $this->hideOthersMemos($this->getProject($id, $ownerPkey), $uploaderPkey, $ownerPkey);
				$out['project']->isOwner = !$isCollaborativeEdit;
				$out['project']->isReadOnly = false;
			}
			$this->unlockUpload('project', $id, $ownerPkey);
			return array('refused' => $out);
		}

		if($makeVersion) $this->createVersion($id);
		if($short){
			// (A collaborator's save never moves the project's time, as in insertProject.)
			if($found && !$isCollaborativeEdit && $sent > $stored){
				$this->neodb->query("match (p:Project) where p.id = $id and p.userpkey = $ownerPkey set p.modified_timestamp = $sent, p.uploaddate = " . time());
			}
			$data = $this->getProject($id, $ownerPkey);
		}else{
			$data = $this->insertProject(json_encode($project), null, $isCollaborativeEdit, $ownerPkey, $uploaderPkey);
		}
		$this->unlockUpload('project', $id, $ownerPkey);
		return array('data' => $this->hideOthersMemos($data, $uploaderPkey, $ownerPkey));
	}

	/**
	 * Saves one spot sent under a dataset (POST /db/projectdatasetsspots, /db/datasetsinglespot)
	 * and says when it was not taken. $this->userpkey must be the project's owner.
	 *
	 * Refused, with a code:
	 *   older          the server's copy is newer (an equal time is taken, as before)
	 *   deleted        last changed at or before its recorded delete (projectDeletions)
	 *   other_dataset  the server has the spot in another dataset only
	 *   changed        expected_modified_timestamp is not the stored time
	 *   missing        expected_modified_timestamp was sent and the server has no such spot
	 *   future         modified more than a day from now
	 *   bad_id         no usable id
	 * changed, missing and future come only to a sender that uses expected_modified_timestamp.
	 * A sender that does not cannot read a refusal either: the released web app says "Changes
	 * saved" whatever the reply is. So its edit of a spot that sits in another dataset is saved
	 * where the spot is, when the sender may change that dataset; the spot stays in one dataset.
	 *
	 * @param object $feature       the spot
	 * @param array  $o  projectid, datasetid, uploader (pkey), checked (the sender uses expected_...),
	 *                   deleted (recorded spot deletes, id => ms; changed in place), mayEdit (callable: maker pkey => bool)
	 * @return array ['data' => insertSpot's answer, 'dataset' => dataset it is in] or ['refused' => entry for the reply]
	 */
	public function saveDatasetSpot($feature, &$o){
		$owner = (int)$this->userpkey;
		$key = $this->idKey($feature->properties->id ?? '');
		$refuse = function($code, $stored = null, $more = array()) use ($key){
			return array('refused' => array('type' => 'spot', 'id' => ctype_digit($key) ? (int)$key : $key, 'code' => $code, 'modified_timestamp' => $stored) + $more);
		};
		if(!preg_match('/^[0-9]{1,18}$/', $key)) return $refuse('bad_id');
		$datasetid = (int)$o['datasetid'];
		$sent = (int)($feature->properties->modified_timestamp ?? 0);
		$expected = $this->expectedTimestamp($feature->properties);
		$checked = $o['checked'] || $expected !== null;

		// Look and save as one step; insertSpot and moveSpotToDataset take the same lock.
		$this->lockUpload('spot', $key, $owner);
		try{
			$rows = $this->neodb->get_results("match (s:Spot) where s.id = $key and s.userpkey = $owner
				optional match (d:Dataset)-[:HAS_SPOT]->(s) optional match (p:Project)-[:HAS_DATASET]->(d)
				return s.modified_timestamp as mt, d.id as did, d.created_by as cb, p.id as pid");
			$stored = null;
			$homes = array();
			foreach(($rows ?: array()) as $r){
				$stored = (int)$r->value('mt');
				if($r->value('did') != "") $homes[$this->idKey($r->value('did'))] = array('maker' => (int)($r->value('cb') ?: $owner), 'project' => $this->idKey($r->value('pid')));
			}

			if($checked && $this->isFarFuture($sent)) return $refuse('future', $stored);
			if(isset($o['deleted'][$key]) && $sent <= $o['deleted'][$key]) return $refuse('deleted', $stored, array('deleted_at' => $o['deleted'][$key]));

			$into = $datasetid;
			if($homes && !isset($homes[(string)$datasetid])){
				$into = (int)array_key_first($homes);
				$may = !$checked;
				foreach($homes as $home){
					if($home['project'] !== (string)$o['projectid'] && (int)$o['uploader'] !== $owner) $may = false;
					elseif(!$o['mayEdit']($home['maker'])) $may = false;
				}
				if(!$may) return $refuse('other_dataset', $stored, array('dataset_id' => $into));
			}

			if($expected !== null && $stored === null) return $refuse('missing');
			if($expected !== null && $stored !== $expected) return $refuse('changed', $stored);
			if($stored > 0 && $sent > 0 && $stored > $sent){
				// (A spot in no dataset is linked again, as before; its newer copy stays.)
				if(!$homes) $this->addSpotToDataset($datasetid, $key);
				return $refuse('older', $stored);
			}

			$project = $into === $datasetid ? $o['projectid'] : $homes[(string)$into]['project'];
			$this->setSampleSyncContext($project, $into);
			$data = $this->insertSpot(json_encode($feature, JSON_PRETTY_PRINT), null, $owner, $o['uploader']);
			$this->clearSampleSyncContext();
			if($into === $datasetid) $this->addSpotToDataset($datasetid, $key, "HAS_SPOT");

			if(isset($o['deleted'][$key])){
				$this->clearFieldDeletions($o['projectid'], $owner, array(array('type' => 'spot', 'id' => $key)));
				unset($o['deleted'][$key]);
			}
			return array('data' => $data, 'dataset' => $into);
		}finally{
			$this->unlockUpload('spot', $key, $owner);
		}
	}

	// Ids and times of a project's datasets and their spots, without the records.
	// $dataset_id: only that dataset.
	public function getSpotTimestamps($project_id, $owner_pkey, $dataset_id = null){
		$project_id = (int)$project_id;
		$owner_pkey = (int)$owner_pkey;
		$one = $dataset_id === null ? "" : " and d.id = " . (int)$dataset_id;
		$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.id = $project_id and p.userpkey = $owner_pkey$one
			optional match (d)-[:HAS_SPOT]->(s:Spot) return d.id as did, d.modified_timestamp as dmt, s.id as sid, s.modified_timestamp as smt");
		$out = array();
		foreach(($rows ?: array()) as $r){
			$did = $this->idKey($r->value('did'));
			if(!isset($out[$did])) $out[$did] = array('id' => (int)$did, 'modified_timestamp' => $r->value('dmt') === null ? null : (int)$r->value('dmt'), 'spots' => array());
			if($r->value('sid') !== null) $out[$did]['spots'][$this->idKey($r->value('sid'))] = array('id' => $r->value('sid'), 'modified_timestamp' => $r->value('smt') === null ? null : (int)$r->value('smt'));
		}
		foreach($out as $k => $d) $out[$k]['spots'] = array_values($d['spots']);
		return array_values($out);
	}

	// Some of a dataset's spots, as getDatasetSpots gives them all.
	public function getSomeDatasetSpots($dataset_id, $owner_pkey, $ids){
		$dataset_id = (int)$dataset_id;
		$owner_pkey = (int)$owner_pkey;
		$list = implode(',', array_map('intval', $ids));
		if($list === '') return "";
		return $this->getFeatureCollection("match (a:Dataset)-[r:HAS_SPOT]->(s:Spot) where a.userpkey=$owner_pkey and a.id=$dataset_id and s.id in [$list] optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;");
	}

	// Records spot delete marks; the newest sent for a spot replaces the one
	// before. $items: list of ['id' => spot id, 'mark' => text, 'deleted_at' => ms].
	public function recordSpotDeleteMarks($project_id, $owner_pkey, $deleted_by_pkey, $items){
		$count = 0;
		foreach($items as $item){
			$this->db->prepare_query(
				"INSERT INTO spot_delete_marks (strabo_project_id, project_owner_user_pkey, spot_id, mark, deleted_at, deleted_by_user_pkey)
				 VALUES ($1, $2, $3, $4, $5, $6)
				 ON CONFLICT (strabo_project_id, project_owner_user_pkey, spot_id)
				 DO UPDATE SET mark = EXCLUDED.mark, deleted_at = EXCLUDED.deleted_at, deleted_by_user_pkey = EXCLUDED.deleted_by_user_pkey, recorded_at = now()",
				array((string)$project_id, (int)$owner_pkey, (string)$item['id'], $item['mark'], (int)$item['deleted_at'], (int)$deleted_by_pkey));
			$count++;
		}
		return $count;
	}

	// Takes deleted templates out of a project (an object, changed in place):
	// out of the list of their kind and the switched-on copies beside it
	// (measurements keep theirs as two flat lists, every other kind as
	// {templates, active, isInUse}). $deleted: [template id => anything].
	// Returns how many were taken from the lists.
	public function dropDeletedTemplates($project, $deleted){
		if(empty($deleted) || !isset($project->templates) || !is_object($project->templates)) return 0;
		$removed = 0;
		$left = function($list) use ($deleted){
			$kept = [];
			foreach($list as $t){
				if(isset($t->id) && isset($deleted[(string)$t->id])) continue;
				$kept[] = $t;
			}
			return $kept;
		};
		$box = $project->templates;
		foreach(get_object_vars($box) as $key => $value){
			if($key === 'measurementTemplates' || $key === 'activeMeasurementTemplates'){
				if(!is_array($value)) continue;
				$kept = $left($value);
				if($key === 'measurementTemplates') $removed += count($value) - count($kept);
				$box->$key = $kept;
			}else if(is_object($value)){
				foreach(['templates', 'active'] as $part){
					if(!isset($value->$part) || !is_array($value->$part)) continue;
					$kept = $left($value->$part);
					if($part === 'templates') $removed += count($value->$part) - count($kept);
					$value->$part = $kept;
				}
			}
		}
		return $removed;
	}

	// Takes deleted memos and tags out of a merged project (an object, changed
	// in place). A memo whose copy was edited after its delete (newer
	// modified_timestamp) stays, and its delete record is dropped: someone
	// wrote in it since, and an edit must never be lost.
	public function dropDeletedItems($project, $owner_pkey){
		if(!isset($project->id)) return;
		$del = $this->getFieldDeletions($project->id, $owner_pkey);
		$this->dropDeletedTemplates($project, $del['template']);
		if(empty($del['report']) && empty($del['tag']) && empty($del['tag_spot'])) return;

		if(!empty($del['report']) && isset($project->reports) && is_array($project->reports)){
			$kept = [];
			foreach($project->reports as $r){
				$rid = isset($r->id) ? (string)$r->id : '';
				if($rid === '' || !isset($del['report'][$rid])){
					$kept[] = $r;
					continue;
				}
				$modified = isset($r->modified_timestamp) ? (int)$r->modified_timestamp : 0;
				if($modified > $del['report'][$rid]){
					$kept[] = $r;
					$this->db->prepare_query(
						"DELETE FROM field_deletions WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND item_type = 'report' AND item_id = $3",
						array((string)$project->id, (int)$owner_pkey, $rid));
				}
			}
			$project->reports = $kept;
		}

		if((!empty($del['tag']) || !empty($del['tag_spot'])) && isset($project->tags) && is_array($project->tags)){
			$kept = [];
			foreach($project->tags as $t){
				$tid = isset($t->id) ? (string)$t->id : '';
				if($tid !== '' && isset($del['tag'][$tid])) continue;
				// A spot taken out of a tag stays out (the merge unions spots).
				if($tid !== '' && !empty($del['tag_spot']) && isset($t->spots) && is_array($t->spots)){
					$spots = [];
					foreach($t->spots as $sp){
						if(!isset($del['tag_spot'][$tid.'/'.(is_float($sp) ? sprintf('%.0f', $sp) : (string)$sp)])) $spots[] = $sp;
					}
					$t->spots = $spots;
				}
				$kept[] = $t;
			}
			$project->tags = $kept;
		}
	}

	/**
	 * Takes the "only me" memos of other people out of a project that is about to be sent to $reader.
	 *
	 * For answers and downloads only, NEVER for a project that is stored again, versioned or copied.
	 * An app that was not sent a memo cannot delete it by uploading the project: mergeReports() keeps
	 * every stored memo an upload does not have.
	 *
	 * A memo without an author belongs to the project's owner (as in mergeReports and the Field Book).
	 *
	 * @param object $project what getProject() or insertProject() returned
	 * @param int $reader who gets it; 0 for the public
	 * @param int $ownerPkey the project's owner; 0 when it is somebody other than the reader
	 */
	public function hideOthersMemos($project, $reader, $ownerPkey){
		if(!is_object($project) || !isset($project->reports) || !is_array($project->reports)) return $project;
		$kept = array();
		foreach($project->reports as $r){
			$privacy = is_object($r) ? ($r->report_privacy ?? $r->privacy ?? '') : '';
			if($privacy === 'only_me'){
				$author = !empty($r->straboUserId) ? (int)$r->straboUserId : (int)$ownerPkey;
				if((int)$reader <= 0 || $author !== (int)$reader) continue;
			}
			$kept[] = $r;
		}
		if(count($kept) === count($project->reports)) return $project;
		if($kept) $project->reports = $kept;
		else unset($project->reports);   // as a project without memos is sent
		return $project;
	}

	// Per-report merge with per-section ownership rules:
	//   - If uploader owns the report (the stored report's straboUserId === uploader pkey),
	//     the incoming report wins everywhere except comments, which are merged.
	//   - Otherwise the server's report wins everywhere except comments.
	// Reports missing straboUserId are treated as owned by the project owner so
	// legacy data behaves the same as it did before this rule existed (owner
	// uploads still fully overwrite their own reports; collaborators stay locked
	// out of them).
	private function mergeReports($incoming_reports, $server_reports, $uploader_pkey, $project_owner_pkey){
		if(!is_array($incoming_reports) && !is_object($incoming_reports)){
			$incoming_reports = [];
		}
		if(!is_array($server_reports) && !is_object($server_reports)){
			$server_reports = [];
		}

		$server_by_id = [];
		foreach($server_reports as $sr){
			$server_by_id[$sr->id] = $sr;
		}

		$out = [];
		$seen_ids = [];

		foreach($incoming_reports as $in_r){
			$seen_ids[$in_r->id] = true;
			$server_r = isset($server_by_id[$in_r->id]) ? $server_by_id[$in_r->id] : null;

			if($server_r === null){
				// Older apps do not say who wrote a memo, and one without an author counts as the
				// project owner's: a collaborator's new memo would be hidden from its own writer.
				if(empty($in_r->straboUserId) && (int)$uploader_pkey > 0 && (int)$uploader_pkey !== (int)$project_owner_pkey){
					$in_r->straboUserId = (int)$uploader_pkey;
				}
				$out[] = $in_r;
				continue;
			}

			// The stored author comes first: an upload cannot make somebody else's memo its own.
			$report_owner_pkey = $server_r->straboUserId ?? $in_r->straboUserId ?? $project_owner_pkey;
			$uploader_is_owner = ((int)$uploader_pkey === (int)$report_owner_pkey);

			$base = $uploader_is_owner ? $in_r : $server_r;
			$base->comments = $this->mergeReportComments(
				$in_r->comments ?? [],
				$server_r->comments ?? []
			);

			$out[] = $base;
		}

		foreach($server_reports as $sr){
			if(!isset($seen_ids[$sr->id])){
				$out[] = $sr;
			}
		}

		return $out;
	}

	private function mergeReportComments($incoming_comments, $server_comments){
		if(!is_array($incoming_comments) && !is_object($incoming_comments)){
			$incoming_comments = [];
		}
		if(!is_array($server_comments) && !is_object($server_comments)){
			$server_comments = [];
		}

		$incoming_ids = [];
		foreach($incoming_comments as $c){
			$incoming_ids[$c->id] = true;
		}

		$out = [];
		foreach($incoming_comments as $c){
			$out[] = $c;
		}
		foreach($server_comments as $c){
			if(!isset($incoming_ids[$c->id])){
				$out[] = $c;
			}
		}
		return $out;
	}

	/**
	 * @deprecated Use CollaborationAuth::getProjectContext() instead.
	 * This method is kept for backwards compatibility but is no longer used
	 * by the new collaboration model. Controllers should use the CollaborationAuth
	 * service for authorization checks.
	 */
	/**
	 * @deprecated Use CollaborationAuth service instead.
	 * This function has been replaced by the CollaborationAuth service (db/services/CollaborationAuth.php)
	 * which provides proper authorization checks using the new ownership model (userpkey + created_by).
	 * Commented out 2025-12-24 during collaboration cleanup.
	 */
	/*
	public function getCollabInfo($projectid) {

		//This is a helper class that gets collaboration info for a given project
		$out = new stdClass();

		//collab :	pkey 	strabo_project_id 	project_owner_user_pkey 	collaborator_user_pkey 	collaboration_level 	accepted 	created_date 	accepted_date 	uuid 	disabled
		//users:	 pkey 	firstname 	lastname 	email 	password 	hash 	active 	userlevel 	profileimage 	signup_date 	deleted 	orcid_token 	macrostrat_token

		//need to check accepted, and disabled fields too. Set to readonly as necessary.

		//echo "select * from collaborators where strabo_project_id = '$projectid'";exit();

		$collabcount = $this->db->get_var_prepared("
			select count(*) from collaborators where strabo_project_id = $1
		",array($projectid));


		//Check to see if user owns a project with this id:
		$usercount = $this->neodb->get_var("match (p:Project) where p.userpkey = $this->userpkey and p.id = $projectid return count(p)");


		//echo "match (p:Project) where p.userpkey = $this->userpkey and p.id = $projectid return count(p);\n";
		//echo "usercount: $usercount";exit();
		if($usercount > 0){
			$out->isOwner = TRUE;
			//Get neoid for project since we know owner
			$out->neoid = $this->neodb->get_var("match (p:Project) where p.userpkey = $this->userpkey and p.id = $projectid return id(p) as neoid");
		}else{
			$out->isOwner = FALSE;
		}

		if($collabcount > 0){
			$out->isCollaborativeProject = TRUE;
			$out->ownerpkey = $this->db->get_var_prepared("select project_owner_user_pkey from collaborators where strabo_project_id = $1",array($projectid));

			//Also get user's collaboration (if they are one)
			$collabrow = $this->db->get_row_prepared("select * from collaborators where strabo_project_id = $1 and collaborator_user_pkey = $2 and accepted = true and disabled = false",array($projectid, $this->userpkey));

			if($collabrow->pkey != ""){
				$out->isUserCollaborator = TRUE;
				$out->collaborationLevel = $collabrow->collaboration_level;
				$out->ownerpkey = $collabrow->project_owner_user_pkey;
				//Get neoid for project since we have collab info here
				$out->neoid = $this->neodb->get_var("match (p:Project) where p.userpkey = $collabrow->project_owner_user_pkey and p.id = $projectid return id(p) as neoid");
			}else{
				$out->isUserCollaborator = FALSE;
				$out->collaborationLevel = "none";
			}

			//Also check for "halted" collaboration. If collabcount > 0 and all disabled, collab is now halted
			$enabledcount = $this->db->get_var_prepared("select count(*) from collaborators where strabo_project_id = $1 and disabled = false",array($projectid));
			if($enabledcount > 0){
				$out->isHalted = FALSE;
			}else{
				$out->isHalted = TRUE;
			}

		}else{
			$out->isCollaborativeProject = FALSE;
			$out->isUserCollaborator = FALSE;
			$out->collaborationLevel = "none";
		}

		return $out;
	}
	*/

	public function throwJSONError($message){
		$out = new stdClass();
		$out->Error = $message;
		header('HTTP/1.0 403 Forbidden');
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode($out);
		exit();
	}

	/**
	 * Insert or update a project.
	 *
	 * Authorization is handled by controllers using CollaborationAuth service.
	 * This method assumes the caller has already verified edit permissions and
	 * set $this->userpkey to the effective owner.
	 *
	 * @param string $injson JSON data for the project
	 * @param int|null $thisid Project ID (optional, can be in JSON)
	 * @param bool $isCollaborativeEdit If true, merge data using combineCollaborativeProject
	 * @param int|null $ownerPkeyOverride Override the owner pkey (for collaborative edits)
	 * @param int|null $uploaderPkey The real uploading user's pkey, before any controller-side userpkey swap. Used by the per-report ownership check in combineCollaborativeProject; falls back to $this->userpkey when not provided.
	 * @return object The created/updated project data
	 */
	// Top-level keys of a project upload that insertProject stores in fields of their own.
	const PROJECT_KNOWN_KEYS = array('id', 'modified_timestamp', 'date', 'preferences', 'tools', 'description',
		'other_maps', 'other_features', 'rock_units', 'tags', 'relationships', 'templates', 'reports',
		'relationship_types', 'useContinuousTagging');

	// Top-level keys the server itself writes or answers with. The apps send them back with
	// the project they downloaded; they are never stored from an upload.
	const PROJECT_SERVER_KEYS = array('self', 'isReadOnly', 'isOwner', 'owner_name', 'owner_email',
		'owner_straboUserId', 'isCollaborativeProject', 'isCollaborationHalted', 'Error', 'userpkey', 'public',
		'projecttype', 'uploaddate', 'centroid', 'datecreated', 'projectname', 'expected_modified_timestamp');

	// Largest size of all extra keys of one project together, as JSON.
	const PROJECT_EXTRA_MAX_BYTES = 1048576;

	/**
	 * The extra top-level keys of a project upload: every key that is neither one the server
	 * stores in a field of its own nor one the server writes itself. They are kept as they
	 * come, in the node property json_extra, and getProject gives them back at the top level.
	 * A key with the value null is in the result too: it asks for that key to be removed.
	 * Names: a letter first, then letters, digits and underscores, 64 at most; not json_... or desc_...
	 *
	 * @param object|null $upload The decoded upload
	 * @return array key => value
	 */
	public function projectExtraKeys($upload){
		$out = array();
		if(!is_object($upload)) return $out;
		foreach($upload as $key=>$value){
			$key = (string)$key;
			if(in_array($key, self::PROJECT_KNOWN_KEYS, true) || in_array($key, self::PROJECT_SERVER_KEYS, true)) continue;
			if(!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $key)) continue;
			if(strncmp($key, 'json_', 5) === 0 || strncmp($key, 'desc_', 5) === 0) continue;
			$out[$key] = $value;
		}
		return $out;
	}

	public function insertProject($injson, $thisid=null, $isCollaborativeEdit=false, $ownerPkeyOverride=null, $uploaderPkey=null){

		if($thisid != ""){
			$thisid = (int) $thisid;
		}

		// Also look for id in JSON
		$upload = json_decode($injson);
		foreach($upload as $key=>$value){
			if($key == "id"){
				$thisid = (int) $value;
			}
		}

		// Extra keys are read from the upload as it came: for a collaborative edit the
		// combined project below starts from the server's copy, not from the upload.
		$incoming_extra = $this->projectExtraKeys($upload);

		// Determine how to merge the project data
		// For collaborative edits: merge tags, reports, etc. with existing project
		// For normal edits: standard combination
		if($isCollaborativeEdit && $ownerPkeyOverride !== null){
			$injson = $this->combineCollaborativeProject($injson, $ownerPkeyOverride, $uploaderPkey);
		}else{
			$injson = $this->combineNormalProject($injson);
		}

		// Use the effective owner (set by controller, or override for collab)
		$ownerPkey = $ownerPkeyOverride ?? $this->userpkey;
		

		
		//$injson = $this->combineNormalProject($injson);

		$upload = json_decode($injson);
		unset($upload->expected_modified_timestamp);   // part of the request, never stored

		$dbaction="new";

		foreach($upload as $key=>$value){
			if($key=="id"){
				$thisid= (int) $value;
			}
		}

		foreach($upload as $key=>$value){
			if($key=="modified_timestamp"){
				$incoming_timestamp=(int)$value;
			}
		}

		if(empty($thisid)){
			foreach($upload as $key=>$value){
				if($key=="self"){
					$thisid = (int) end(explode("/",$value));
				}
			}

		}

		// Mutual exclusion for the existence-probe → createNode window; see
		// lockUploadKey. Released at every return below.
		$projectLockKey = null;
		$server_json_tags = null;
		$server_json_extra = null;

		if($thisid != ""){

			$projectLockKey = "project:" . $thisid . ":" . $ownerPkey;
			$this->lockUploadKey($projectLockKey);

			$record=$this->neodb->getRecord("match (p:Project {id:$thisid, userpkey:$ownerPkey}) return id(p) as id,p");
			if($record){
				$projectid=$record->get("id");
				$node_values = $record->get("p")->values();
				$server_timestamp = $node_values["modified_timestamp"];
				// Pre-update json_tags, kept for the search-sync tag diff below.
				if(isset($node_values["json_tags"])){
					$server_json_tags = $node_values["json_tags"];
				}
				if(isset($node_values["json_extra"])){
					$server_json_extra = $node_values["json_extra"];
				}


				$dbaction="update";
			}
		}

		// Prevent former collaborators from uploading their own version of a project
		// This check only applies when creating a NEW project as owner (not collaborative edit)
		if($dbaction == "new" && !$isCollaborativeEdit && $thisid != ""){
			require_once(__DIR__ . '/services/CollaborationAuth.php');
			$collabAuth = new CollaborationAuth($this->db, $this->neodb);
			$canUpload = $collabAuth->canUploadProjectAsOwner($thisid, $this->userpkey);
			if(!$canUpload['allowed']){
				if($projectLockKey !== null){
					$this->unlockUploadKey($projectLockKey);
				}
				$result = new stdClass();
				$result->Error = $canUpload['reason'];
				return $result;
			}
		}

		$newproject = array();

		// first the spot-level items
		// ************************************************************
		$newproject["id"]=$thisid;
		$newproject['userpkey']=$ownerPkey;
		if($upload->modified_timestamp!=""){ $newproject["modified_timestamp"] = (int) $upload->modified_timestamp; }
		if($upload->date!=""){ $newproject["date"]=$upload->date; }

		if($upload->preferences!=""){ $newproject["preferences"]=json_encode($upload->preferences); }

		if($upload->preferences->public){
			$newproject['public']=true;
		}

		if($upload->tools!=""){ $newproject["tools"]=json_encode($upload->tools); }

		if(!empty($upload->description)){
			foreach($upload->description as $key=>$value){
				if(is_array($value)||is_object($value)){
					$value = json_encode($value);
				}

				$newproject["desc_".$key]=$value;
			}
		}

		//also look for other_maps here.
		if($upload->other_maps!=""){ $newproject["other_maps"]=json_encode($upload->other_maps); }

		if($upload->description!=""){ $newproject["json_description"]=json_encode($upload->description); }
		if($upload->other_features!=""){ $newproject["json_other_features"]=json_encode($upload->other_features); }
		if($upload->rock_units!=""){ $newproject["json_rock_units"]=json_encode($upload->rock_units); }
		if($upload->tags!=""){ $newproject["json_tags"]=json_encode($upload->tags); }
		if($upload->relationships!=""){ $newproject["json_relationships"]=json_encode($upload->relationships); }

		if($upload->templates!=""){ $newproject["json_templates"]=json_encode($upload->templates); }
		if($upload->reports!=""){ $newproject["json_reports"]=json_encode($upload->reports); }
		if($upload->relationship_types!=""){ $newproject["json_relationship_types"]=json_encode($upload->relationship_types); }
		if($upload->useContinuousTagging=="1"){
			$newproject["useContinuousTagging"]="true";
		}else{
			$newproject["useContinuousTagging"]="false";
		}

		// now rock_units
		// ************************************************************
		if(!empty($upload->rock_units)){
			$rockunits=array();
			$runum=0;
			foreach($upload->rock_units as $ru){
				$rockunits[$runum]["userpkey"]=$ownerPkey;
				foreach($ru as $key=>$value){
					if(is_array($value)||is_object($value)){ $value = json_encode($value); }
					if($key=="id"){
						$rockunits[$runum][$key]=(int)$value;
					}else{
						if($value!=""){
							$rockunits[$runum][$key]=$value;
						}
					}
				}
				$runum++;
			}
		}

		// now tags
		// ************************************************************
		if(!empty($upload->tags)){
			$tags=array();
			$tagnum=0;
			foreach($upload->tags as $t){
				$tags[$tagnum]["userpkey"]=$ownerPkey;
				foreach($t as $key=>$value){
					if(is_array($value)||is_object($value)){ $value = json_encode($value); }
					if($key=="id"){
						$tags[$tagnum][$key]=(int)$value;
					}else{
						if($value!=""){
							$tags[$tagnum][$key]=$value;
						}
					}
				}
				$tagnum++;
			}
		}

		// now relationships
		// ************************************************************
		if(!empty($upload->relationships)){
			$relationships=array();
			$relnum=0;
			foreach($upload->relationships as $rel){

				$relationships[$relnum]["userpkey"]=$ownerPkey;
				foreach($rel as $key=>$value){
					if(is_array($value)||is_object($value)){ $value = json_encode($value); }
					if($key=="id"){
						$relationships[$relnum][$key]=(int)$value;
					}else{
						if($value!=""){
							$relationships[$relnum][$key]=$value;
						}
					}
				}
				$relnum++;
			}
		}

		// Extra keys: a key in the upload replaces the stored value whole, a key the upload
		// lacks is kept (an upload from an app that does not know the key must not remove it),
		// a key sent as null is removed.
		$extra = json_decode((string)$server_json_extra);
		if(!is_object($extra)){ $extra = new stdClass(); }
		unset($extra->expected_modified_timestamp);   // kept as an extra key until 2026-12-22
		foreach($incoming_extra as $key=>$value){
			if($value === null){
				unset($extra->$key);
			}else{
				$extra->$key = $value;
			}
		}
		$extra_json = json_encode($extra);
		if($extra_json === false || ($incoming_extra && strlen($extra_json) > self::PROJECT_EXTRA_MAX_BYTES)){
			if($projectLockKey !== null){
				$this->unlockUploadKey($projectLockKey);
			}
			$result = new stdClass();
			$result->Error = "The project's extra top-level keys are too large to store (limit ".self::PROJECT_EXTRA_MAX_BYTES." bytes as JSON). Nothing was saved.";
			return $result;
		}
		if(count(get_object_vars($extra)) > 0){
			$newproject["json_extra"] = $extra_json;
		}
		// The answer shows what is stored now.
		foreach($this->projectExtraKeys($upload) as $key=>$value){ unset($upload->$key); }
		foreach($extra as $key=>$value){ $upload->$key = $value; }

		$newproject['projecttype']="app";
		$newproject['uploaddate']=time();

		if($dbaction=="updateeeeeeeeeeeeeeeeeeee"){
			//fix tags if necessary

			$incomingTags = json_decode($newproject['json_tags']);

			echo "incoming\n"; $this->dumpVar($incomingTags);

			$existingTags = $this->neodb->get_var("match (p:Project) where p.id = ".$newproject["id"]." return p.json_tags;");
			$existingTags = json_decode($existingTags);

			echo "existing:\n"; $this->dumpVar($existingTags);

			if($incomingTags != "" || $existingTags != ""){
				$newTags = $this->combineTags($incomingTags, $existingTags);
				if(!empty($newTags)){
					$upload->tags = $newTags;
				}

				//Deleting tag not working, so we're just going to overwrite using incoming tags JMA 20240913
				$combinedTags = json_encode($incomingTags);
				$newproject['json_tags'] = $combinedTags;
			}

		}

		$newprojectjson = json_encode($newproject);

		if($dbaction=="new"){

			//$this->logToFile("New Project");

			//********************************************************************
			// create new project node, and then add other nodes
			//********************************************************************
			$projectid = $this->neodb->createNode($newprojectjson,"Project");
			$userid = $this->neodb->get_var("match (a:User) where a.userpkey=".$ownerPkey." return id(a)");
			// (u)-[:HAS_PROJECT]->(p) is the authoritative ownership edge —
			// StraboSearch extraction and every anchored walk require it;
			// without it the project is invisible to search. (Disabled
			// 2025-12-06 during collab work; projects created since lack
			// the edge — heal_ownerless_projects.php repairs them.)
			if($userid !== null && $userid !== ""){
				$this->neodb->addRelationship($userid, $projectid, "HAS_PROJECT","User","Project");
			}

		}elseif($dbaction=="update"){

			//$this->logToFile("Update Project");

			//********************************************************************
			// existing project was found, update here
			// remove relationships and other nodes for insertion afterwards
			// we don't want to delete the node, because it might have spots
			// associated with it.
			//********************************************************************

			$projectstarttime=microtime(true);

			//$this->deleteProjectReltationships($thisid);

			//$this->neodb->query("match (a:Project)-[r]-(of:Relationship) where id(a)=$projectid and a.userpkey=$this->userpkey delete r,of;");
			//$this->neodb->query("match (a:Project)-[rr]-(ru:RockUnit) where id(a)=$projectid and a.userpkey=$this->userpkey delete rr,ru;");
			//$this->neodb->query("match (a:Project)-[rt]-(t:Tag) where id(a)=$projectid and a.userpkey=$this->userpkey delete rt,t;");

			$this->neodb->updateNode($projectid,$newprojectjson,"Project");

			// Self-heal the ownership edge (CREATE UNIQUE = no-op when
			// present): projects created 2025-12→2026-08 lack it.
			$userid = $this->neodb->get_var("match (a:User) where a.userpkey=".$ownerPkey." return id(a)");
			if($userid !== null && $userid !== ""){
				$this->neodb->addRelationship($userid, $projectid, "HAS_PROJECT","User","Project");
			}

			$totalprojecttime = microtime(true)-$projectstarttime;
			//$this->logToFile("Update project took: ".$totalprojecttime." secs","Project Time");

		}

		$projectstarttime=microtime(true);

		if($dbaction=="newwwww" || $dbaction=="updateeeeee"){

			//put in rockunits
			if($rockunits){
				foreach($rockunits as $ru){
					$json = json_encode($ru);
					$ruid = $this->neodb->createNode($json,"RockUnit");
					$this->neodb->addRelationship($projectid, $ruid, "HAS_ROCK_UNIT","Project","RockUnit");
				}
			}

			//put in tags
			if($tags){
				foreach($tags as $tag){
					$json = json_encode($tag);
					$tagid = $this->neodb->createNode($json,"Tag");
					$this->neodb->addRelationship($projectid, $tagid, "HAS_TAG","Project","Tag"); //was HAS_TAG (10-28-2016 JMA)
				}
			}

			//put in relationships
			if($relationships){
				foreach($relationships as $relationship){
					$json = json_encode($relationship);
					$relationshipid = $this->neodb->createNode($json,"Relationship");
					$this->neodb->addRelationship($projectid, $relationshipid, "HAS_RELATIONSHIP","Project","Relationship");
				}
			}
		}

		$totalprojecttime = microtime(true)-$projectstarttime;
		//$this->logToFile("rockunits, tags, and relationships took: ".$totalprojecttime." secs","Project Time");

		$projectstarttime=microtime(true);

		if($dbaction=="update"){
			//$this->buildProjectRelationships($thisid);
		}

		// Ensure Postgres has a project row mirroring Neo4j. This was previously only
		// written from buildPgDataset, which never fires for empty projects (no spots
		// -> no centroid -> guarded query short-circuits), leaving the collaboration
		// flow unable to find the project. Runs on every project POST so updates
		// flow through to PG too.
		$this->buildPgProject($thisid, $ownerPkey);

		$this->setProjectCenter($thisid, $ownerPkey);

		// StraboSearch live-sync (§5.3): refresh the denormalized
		// project_name / project_ispublic on this project's index slice from
		// the PG row buildPgProject just rebuilt. Cheap UPDATE; the
		// documented Field-rename searchtext staleness applies.
		require_once __DIR__ . '/lib/search_sync.php';
		field_search_sync_project_meta($this->db, $thisid, $ownerPkey);

		// json_tags amendment: a PROJECT-ONLY upload (the web app's surgical
		// save) can change tag assignments with no spot or dataset write
		// following, so a changed json_tags must propagate into the
		// tag-derived index columns here. Diff-gated inside the hook; the
		// common tag-unchanged autosave costs one string compare.
		if($dbaction == "update" && isset($newproject['json_tags'])
				&& (string)$newproject['json_tags'] !== (string)$server_json_tags){
			field_search_sync_project_tags($this->db, $this->neodb, $thisid, $ownerPkey,
				$server_json_tags, $newproject['json_tags']);
		}

		$totalprojecttime = microtime(true)-$projectstarttime;
		//$this->logToFile("buildprojectrelationships took: ".$totalprojecttime." secs","Project Time");

		$upload->id=$thisid;
		$upload->self="https://strabospot.org/db/project/$thisid";
		$data=$upload;

		if($projectLockKey !== null){
			$this->unlockUploadKey($projectLockKey);
		}

		return $data;

	}

	/**
	 * Get a dataset by ID.
	 *
	 * @param int $feature_id Dataset ID
	 * @param int|null $createdBy Optional filter by created_by (who created the dataset)
	 * @return object Dataset properties
	 */
	public function getDataset($feature_id, $createdBy = null){
		$feature_id = $this->nodeId($feature_id);

		// Build filter for user access
		if($createdBy !== null){
			$userpkeystring=" and n.created_by = $createdBy";
		}else{
			if($this->userpkey!=99999){
				$userpkeystring=" and n.userpkey = $this->userpkey";
			}else{
				$userpkeystring="";
			}
		}

		//get the feature from neo4j
		$querystring = "MATCH (n:Dataset) WHERE n.id = $feature_id".$userpkeystring." RETURN n, id(n) as id;";

		$records = $this->neodb->query($querystring);

		$count=count($records);

		$properties = [];
		if($count > 0){
			$record = $records[0];

			$project = $record->get("n");
			$properties = $project->values();

			$id = $record->get("id");

			$properties['neoid'] = $id;

		}

		return (object)$properties;

	}

	/**
	 * Get a project by ID.
	 *
	 * @param int $feature_id Project ID
	 * @param int|string $ownerPkey Optional owner pkey to filter by (for collaborative access)
	 * @return object Project properties
	 */
	public function getProject($feature_id, $ownerPkey = ""){
		$feature_id = $this->nodeId($feature_id);

		if($ownerPkey != ""){
			$userpkeystring=" and n.userpkey = $ownerPkey";
		}else{
			if($this->userpkey!=99999){
				$userpkeystring=" and n.userpkey = $this->userpkey";
			}
		}

		$data = new stdClass();

		//get the feature from neo4j
		$querystring = "MATCH (n:Project) WHERE n.id = $feature_id".$userpkeystring." RETURN n;";

		$records = $this->neodb->query($querystring);

		$count=count($records);

		$readonly = false;
		
		if($count == 0){
			//Also look for a collaborator
			$row = $this->db->get_row("select * from collaborators where collaborator_user_pkey = $this->userpkey and strabo_project_id = '$feature_id' and accepted=true and disabled=false");
			$ownerpkey = $row->project_owner_user_pkey;
			if($ownerpkey != ""){
				$querystring = "MATCH (n:Project) WHERE n.id = $feature_id and n.userpkey = $ownerpkey RETURN n;";
				$records = $this->neodb->query($querystring);
				$count=count($records);
				if($row->collaboration_level == "edit"){
					$readonly = false;
				}else{
					$readonly = true;
				}
			}
		}


/*
    [pkey] => 37
    [strabo_project_id] => 17646969651556
    [project_owner_user_pkey] => 8988
    [collaborator_user_pkey] => 3
    [collaboration_level] => edit
    [accepted] => t
    [created_date] => 2025-12-03 10:06:48.619087-05
    [accepted_date] => 2025-12-05 16:15:15.945546-05
    [uuid] => 7f9a5783-94b0-45ea-a996-b0f163f5d309
    [disabled] => f
*/

//echo $count;exit();

		if($count > 0){
			$record = $records[0];

			$project = $record->get("n");
			$properties = $project->values();

			// Extra top-level keys an upload brought (see projectExtraKeys). First, so that
			// nothing below can be replaced by one of them.
			if(isset($properties["json_extra"]) && $properties["json_extra"] != ""){
				$extra = json_decode($properties["json_extra"]);
				if(is_object($extra)){
					foreach($this->projectExtraKeys($extra) as $key=>$value){ $data->$key = $value; }
				}
			}

			foreach($properties as $key=>$value){
				if( substr($key,0,5)!="desc_" && $key!="userpkey" && $key!="id" && $key!="public"
					&& $key!="json_rock_units" && $key!="json_tags" && $key!="json_other_features" && $key!="json_description" && $key!="json_relationships" && $key!="json_reports"
					&& $key!="useContinuousTagging" && $key!="json_relationship_types" && $key!="json_templates"
					&& $key!="preferences" && $key!="tools" && $key!="uploaddate" && $key!="other_maps" && $key!="centroid"
					&& $key!="json_extra"
					){
					$data->$key=$value;
				}
			}

			if($properties["preferences"]!=""){$data->preferences=json_decode($properties["preferences"]);}
			if($properties["tools"]!=""){$data->tools=json_decode($properties["tools"]);}

			if($properties["other_maps"]!=""){$data->other_maps=json_decode($properties["other_maps"]);}
			if($properties["json_rock_units"]!=""){$data->rock_units=json_decode($properties["json_rock_units"]);}
			if($properties["json_tags"]!=""){$data->tags=json_decode($properties["json_tags"]);}
			if($properties["json_other_features"]!=""){$data->other_features=json_decode($properties["json_other_features"]);}
			if($properties["json_description"]!=""){$data->description=json_decode($properties["json_description"]);}
			if($properties["json_relationships"]!=""){$data->relationships=json_decode($properties["json_relationships"]);}

			if($properties["json_templates"]!=""){$data->templates=json_decode($properties["json_templates"]);}
			if($properties["json_reports"]!=""){$data->reports=json_decode($properties["json_reports"]);}
			if($properties["json_relationship_types"]!=""){$data->relationship_types=json_decode($properties["json_relationship_types"]);}
			/*
			if($properties["useContinuousTagging"]!=""){
				$data->useContinuousTagging=true;
			}else{
				$data->useContinuousTagging=false;
			}
			*/
			
			if($properties['userpkey'] == $this->userpkey){
				$isowner = TRUE;
			}else{
				$isowner = FALSE;
			}

			if($properties["useContinuousTagging"]=="true"){
				$data->useContinuousTagging=true;
			}else{
				$data->useContinuousTagging=false;
			}

			$data->id = (int) $feature_id;;

			$data->self="https://strabospot.org/db/project/$feature_id";
			
			$data->isReadOnly = $readonly;
			$data->isOwner = $isowner;

			// Attach project owner name/email
			$ownerPkey = $properties['userpkey'];
			if($ownerPkey !== null && $ownerPkey !== ""){
				$user = $this->db->get_row_prepared("SELECT firstname, lastname, email FROM users WHERE pkey = $1", array($ownerPkey));
				if($user){
					$data->owner_name = trim($user->firstname . ' ' . $user->lastname);
					$data->owner_email = $user->email;
					$data->owner_straboUserId = $ownerPkey;
				}

				require_once(__DIR__ . '/services/CollaborationAuth.php');
				$collabAuth = new CollaborationAuth($this->db, $this->neodb);
				$status = $collabAuth->getCollaborationStatus((string)$feature_id, (int)$ownerPkey);
				$data->isCollaborativeProject = $status['isCollaborative'];
				if($status['isCollaborative']){
					$data->isCollaborationHalted = $status['isHalted'];
				}
			}

		}else{
			//Error, sample not found
			$data->Error = "Project $feature_id not found.";
		}

		return $data;

	}

	/**
	 * The names of the projects that own the given datasets, joined with ", " (the title of the
	 * spreadsheet export). Same ownership rule as getTagsFromDatasetIds.
	 */
	public function getProjectNamesFromDatasetIds($feature_ids, $owner = null){
		$feature_ids = $this->intIdList($feature_ids);
		$ownerstring = ($owner !== null && $owner !== "") ? "and d.userpkey = ".(int)$owner." " : "";
		$names = [];
		$records = $this->neodb->query("MATCH (n:Project)-[:HAS_DATASET]->(d:Dataset) WHERE d.id in [$feature_ids] and n.userpkey = d.userpkey $ownerstring RETURN distinct n.desc_project_name AS name;");
		foreach($records ?: array() as $record){
			$name = (string)$record->get("name");
			if($name !== "" && !in_array($name, $names, true)) $names[] = $name;
		}
		return implode(", ", $names);
	}

	public function getTagsFromDatasetIds($feature_ids, $owner = null){

		$feature_ids = $this->intIdList($feature_ids);
		$tags = [];

		$data = new stdClass();

		// Dataset ids are not unique across accounts: only the project that owns each dataset, and
		// when the caller knows the (access checked) owner, only that owner's datasets (2026-10-21).
		$ownerstring = ($owner !== null && $owner !== "") ? "and d.userpkey = ".(int)$owner." " : "";

		//get the feature from neo4j
		$querystring = "MATCH (n:Project)-[:HAS_DATASET]->(d:Dataset) WHERE d.id in [$feature_ids] and n.userpkey = d.userpkey $ownerstring RETURN distinct(n);";

		$records = $this->neodb->query($querystring);

		$count=count($records);

		if($count > 0){

			foreach($records as $record){

				$project = $record->get("n");
				$properties = $project->values();

				if($properties["json_tags"]!=""){
					$thistags=json_decode($properties["json_tags"]);
					foreach($thistags as $thistag){
						array_push($tags,$this->withoutSyncMark($thistag));
					}
				}

			}
		}

		if(count($tags)==0) $tags="";

		return $tags;

	}

	public function newSearchGetTagsFromDatasetIds($feature_ids){

		$ids = explode(",", $feature_ids);

		$dsidparts = [];

		foreach($ids as $thisid){
			// "userpkey-datasetid" or a bare dataset id from the request, interpolated into Cypher:
			// digits only, anything else is skipped.
			if(!preg_match('/^[0-9]{1,20}(-[0-9]{1,20})?$/', trim($thisid))) continue;
			$parts = explode("-", trim($thisid));
			if($parts[1]!=""){
				$partuserpkey = (int)$parts[0];
				$partdatasetid = (int)$parts[1];
				$dsidparts[] = "( d.id = $partdatasetid and d.userpkey = $partuserpkey)";
			}else{
				$partdatasetid = (int)$parts[0];
				$dsidparts[] = "( d.id = $partdatasetid )";
			}

		}

		$dsidparts = count($dsidparts) ? implode(" or ", $dsidparts) : "false";

		$querystring = "MATCH (n:Project)-[HAS_DATASET]->(d:Dataset) WHERE 1=1 and ($dsidparts) RETURN distinct(n);";

		$tags = [];

		$data = new stdClass();

		//get the feature from neo4j
		$records = $this->neodb->query($querystring);

		$count=count($records);

		if($count > 0){

			foreach($records as $record){

				$project = $record->get("n");
				$properties = $project->values();

				if($properties["json_tags"]!=""){
					$thistags=json_decode($properties["json_tags"]);
					foreach($thistags as $thistag){
						array_push($tags,$this->withoutSyncMark($thistag));
					}
				}

			}
		}

		if(count($tags)==0) $tags="";

		return $tags;

	}

	/**
	 * Get datasets for a project with readonly status.
	 *
	 * The readonly status is determined by the new collaboration model:
	 * - Non-collaborative projects: all datasets editable by owner
	 * - Collaborative projects: user can edit datasets where created_by matches their pkey
	 * - Halted projects: owner can edit all datasets
	 *
	 * @param int $feature_id Project ID
	 * @param int|null $originalUserpkey The original user's pkey (before any owner swap)
	 * @param bool $isOwner Whether the user is the project owner
	 * @param bool $isHalted Whether collaboration is halted
	 * @param string $permissionLevel User's permission level ('owner', 'edit', 'readonly', 'none')
	 * @return array Dataset data with isReadOnly flags
	 */
	public function getProjectDatasets($feature_id, $originalUserpkey = null, $isOwner = true, $isHalted = false, $permissionLevel = 'owner'){
		$feature_id = $this->nodeId($feature_id);

		// Default to current userpkey if not provided
		if($originalUserpkey === null){
			$originalUserpkey = $this->userpkey;
		}

		// Get datasets - use $this->userpkey which may be set to owner by controller
		$querystring = "match (p:Project)-[r:HAS_DATASET]->(d:Dataset) where p.userpkey=$this->userpkey and p.id=$feature_id RETURN d;";

		$featuredata = $this->neodb->get_results($querystring);

		$count = count($featuredata);

		if($count > 0){

			// Collect unique owner pkeys for batch lookup
			$ownerPkeys = array();
			$datasetRows = array();

			foreach($featuredata as $fd){
				$fd = $fd->get("d")->values();
				$datasetRows[] = $fd;
				$ownerPkey = $fd['created_by'] ?? $fd['userpkey'];
				if($ownerPkey !== null){
					$ownerPkeys[$ownerPkey] = true;
				}
			}

			// Batch lookup owner names and emails from PostgreSQL
			$ownerInfo = array();
			foreach(array_keys($ownerPkeys) as $pkey){
				$user = $this->db->get_row_prepared("SELECT firstname, lastname, email FROM users WHERE pkey = $1", array($pkey));
				if($user){
					$ownerInfo[$pkey] = array(
						'name' => trim($user->firstname . ' ' . $user->lastname),
						'email' => $user->email,
						'userpkey' => $pkey
					);
				}
			}

			$x = 0;

			foreach($datasetRows as $fd){

				// Determine readonly status using new collaboration model
				$readonly = true;
				$datasetOwnerPkey = $fd['created_by'] ?? $fd['userpkey'];

				if($isOwner){
					// Owner can always edit their own datasets (created_by matches or no created_by)
					if($datasetOwnerPkey == $originalUserpkey || $isHalted){
						// Owner's dataset or halted project
						$readonly = false;
					}
				}elseif($permissionLevel === 'edit'){
					// Edit collaborator can edit datasets they created
					$datasetCreatedBy = $fd['created_by'] ?? null;
					if($datasetCreatedBy !== null && $datasetCreatedBy == $originalUserpkey){
						$readonly = false;
					}
				}
				// readonly collaborators or no permission = always readonly (default)

				$data['datasets'][$x] = $this->singleDatasetJSON($fd);
				$data['datasets'][$x]['isReadOnly'] = $readonly;

				// Add dataset owner info
				if($datasetOwnerPkey !== null && isset($ownerInfo[$datasetOwnerPkey])){
					$data['datasets'][$x]['owner_name'] = $ownerInfo[$datasetOwnerPkey]['name'];
					$data['datasets'][$x]['owner_email'] = $ownerInfo[$datasetOwnerPkey]['email'];
					$data['datasets'][$x]['owner_straboUserId'] = $ownerInfo[$datasetOwnerPkey]['userpkey'];
				}

				$x++;
			}

		}

		return $data;

	}

	/**
	 * GET /db/projectImages/{id}: every image of the project as {id, modified_timestamp}.
	 * The images on spots, then the images on the project's memos (reports) that no spot
	 * lists (Jessica, 2026-12-08: the app compares these timestamps with its own to decide
	 * what to upload). modified_timestamp is the one sent with the image's upload; null
	 * when the file has not been uploaded.
	 */
	public function getProjectImagesForAPI($projectid){

		if(!preg_match('/^\d+$/', (string)$projectid)) return null;

		//get the feature from neo4j
		$querystring = "match (p:Project {id:$projectid,userpkey:$this->userpkey})-[:HAS_DATASET]->(d:Dataset)-[r:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(i:Image) return i;";
		$featuredata = $this->neodb->get_results($querystring);

		$count=count($featuredata);

		$x=0;
		$listed = array();

		if($count > 0){

			foreach($featuredata as $fd){

				$id=$fd->get("i")->values();

				$data['images'][$x]['id']=$id['id'];
				$data['images'][$x]['modified_timestamp']=$id['modified_timestamp'];
				$listed[(string)$id['id']] = true;

				$x++;
			}

		}

		foreach($this->projectMemoImageTimestamps($projectid) as $id => $modified_timestamp){
			if(isset($listed[(string)$id])) continue;
			$data['images'][$x]['id']=(int)$id;
			$data['images'][$x]['modified_timestamp']=$modified_timestamp;
			$x++;
		}

		return $data;

	}

	/**
	 * The images on a project's memos (reports, kept as JSON on the project): image id =>
	 * the modified_timestamp of its upload, null when no file has been uploaded.
	 *
	 * A memo's image is an Image node no spot links to, stored under whoever uploaded it
	 * (the project's owner or a collaborator), so the nodes are looked up by id among the
	 * project's people only. When two of them uploaded the same image, the newest counts.
	 * $this->userpkey is the project's owner here (the controller sets it).
	 */
	private function projectMemoImageTimestamps($projectid){
		$projectid = $this->nodeId($projectid);

		$out = array();

		$json = $this->neodb->get_var("match (p:Project {id:$projectid,userpkey:$this->userpkey}) return p.json_reports limit 1;");
		$reports = $json != "" ? json_decode((string)$json, true) : null;
		if(!is_array($reports)) return $out;

		foreach($reports as $report){
			if(!is_array($report) || !isset($report['images']) || !is_array($report['images'])) continue;
			foreach($report['images'] as $image){
				$id = is_array($image) && isset($image['id']) ? (string)$image['id'] : "";
				if(preg_match('/^\d+$/', $id)) $out[$id] = null;
			}
		}
		if(!$out) return $out;

		$people = array((int)$this->userpkey => true);
		$rows = $this->db->get_results_prepared(
			"SELECT collaborator_user_pkey FROM collaborators
			 WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND accepted = true",
			array((string)$projectid, (int)$this->userpkey)
		);
		foreach($rows ?: array() as $row){
			$people[(int)$row->collaborator_user_pkey] = true;
		}
		$people = implode(",", array_keys($people));

		foreach(array_chunk(array_keys($out), 500) as $ids){
			$rows = $this->neodb->get_results("match (i:Image) where i.id in [".implode(",", $ids)."] and i.userpkey in [$people] return i.id as id, i.modified_timestamp as t;");
			foreach($rows ?: array() as $row){
				$id = (string)$row->get("id");
				$t = $row->get("t");
				if(!array_key_exists($id, $out) || $t === null || $t === "") continue;
				if($out[$id] === null || (float)$t > (float)$out[$id]) $out[$id] = $t;
			}
		}

		return $out;

	}

	public function findProject($feature_id){
		$feature_id = $this->nodeId($feature_id);

		$querystring = "MATCH (n:Project) WHERE n.id = $feature_id and n.userpkey = $this->userpkey RETURN id(n);";

		$projectid = $this->neodb->get_var($querystring);

		if($projectid != ""){
			return $projectid;
		}else{
			return false;
		}

	}

	public function singleProjectJSON($fd){

		$name=$fd->name;
		$id=$fd->id;

		$datecreated = date("F j, Y, g:i a T P", $fd->datecreated);
		$datasettype = $fd->datasettype;

		$data['name']=$name;
		$data['datecreated']=$datecreated;
		$data['self']="https://strabospot.org/db/dataset/$id";
		$data['datasettype']=$datasettype;

		return $data;

	}

	public function findDatasetInProject($projectid,$datasetid){
		$projectid = $this->nodeId($projectid);
		$datasetid = $this->nodeId($datasetid);

		$querystring = "match (a:Project)-[r:HAS_DATASET]->(b) where a.userpkey=$this->userpkey and a.id=$projectid and b.id=$datasetid return count(*);";
		$count = $this->neodb->get_var($querystring);

		if($count == 0){
			return false;
		}else{
			return true;
		}

	}

	/**
	 * Add a dataset to a project.
	 *
	 * Authorization is handled by controllers using CollaborationAuth service.
	 * This method assumes the caller has already verified permissions.
	 *
	 * @param int $from Project ID
	 * @param int $to Dataset ID
	 * @param string $relationshiptype Relationship type (HAS_DATASET)
	 * @param int|null $ownerPkey Project owner's pkey (for collaborative projects)
	 * @param int|null $originalUploader User who is adding the dataset (for created_by tracking)
	 * @return array Response data
	 */
	public function addDatasetToProject($from, $to, $relationshiptype, $ownerPkey = null, $originalUploader = null){
		$from = $this->nodeId($from);
		$to = $this->nodeId($to);

		//from = project	to = dataset
		$datasetid = $to;
		$projectid = $from;
		$feature_id = $projectid;

		// Determine the effective owner - if ownerPkey is provided, use it (collaborative case)
		// Otherwise use the current user (normal case)
		$effectiveOwner = $ownerPkey ?? $this->userpkey;
		$uploader = $originalUploader ?? $this->userpkey;

		// Look for orphaned dataset (not yet linked to any project)
		// First try to find it with the current user's pkey
		$dvars = $this->neodb->get_results("MATCH (d:Dataset) WHERE d.userpkey = $this->userpkey and d.id = $datasetid and NOT EXISTS ((d)--()) RETURN d, id(d) as neoid;");

		// If not found, also check with the effectiveOwner's pkey (for collaborative case)
		if(empty($dvars) && $effectiveOwner != $this->userpkey){
			$dvars = $this->neodb->get_results("MATCH (d:Dataset) WHERE d.userpkey = $effectiveOwner and d.id = $datasetid and NOT EXISTS ((d)--()) RETURN d, id(d) as neoid;");
		}

		if(!empty($dvars)){
			// Found orphaned dataset - link it to the project
			$drow = $dvars[0];
			$dvals = (object)$drow->get("d")->values();
			$datasetneoid = (int)$drow->get("neoid");

			// Get project Neo4j ID
			$pvars = $this->neodb->get_results("MATCH (p:Project) WHERE p.userpkey = $effectiveOwner and p.id = $projectid RETURN id(p) as neoid;");
			if(!empty($pvars)){
				$projectneoid = (int)$pvars[0]->get("neoid");

				// Create the relationship
				$this->neodb->query("MATCH (from:Project), (to:Dataset) where id(from)=$projectneoid and id(to)=$datasetneoid CREATE UNIQUE (from)-[r:HAS_DATASET]->(to) return id(r)");

				// Update dataset ownership: userpkey = project owner, created_by = who uploaded it
				$this->neodb->query("match (d:Dataset) where id(d) = $datasetneoid set d.userpkey = $effectiveOwner, d.created_by = $uploader return d;");

				header("Dataset added to project", true, 201);
				$data['message']="Dataset $datasetid added to project $feature_id.";
				return $data;
	
			}
		}

		// Not an orphaned dataset - check if it already exists somewhere
		// Check with current user first, then with effectiveOwner (collaborative case
		// where dataset userpkey was reassigned to the project owner)
		$datasetFound = $this->findDataset($datasetid);
		if(!$datasetFound && $effectiveOwner != $this->userpkey){
			$originalPkey = $this->userpkey;
			$this->setuserpkey($effectiveOwner);
			$datasetFound = $this->findDataset($datasetid);
			if(!$datasetFound){
				$this->setuserpkey($originalPkey);
			}
			// If found, keep effectiveOwner set so downstream calls work correctly
		}

		if($datasetFound){

			if(!$this->datasetExistsInOtherProject($datasetid, $feature_id)){

				// See if it already exists in this project
				if(!$this->findDatasetInProject($feature_id, $datasetid)){

					// Add to project using relationship
					$fromNeoId = $this->straboIDToID($from, "Project");
					$toNeoId = $this->straboIDToID($to, "Dataset");
					$self = $this->neodb->addRelationship($fromNeoId, $toNeoId, $relationshiptype, "Project", "Dataset");

					header("Dataset added to project", true, 201);
					$data['message']="Dataset $datasetid added to project $feature_id.";
				}else{
					// Dataset already exists in this project - return same success for idempotency
					header("Dataset added to project", true, 201);
					$data['message']="Dataset $datasetid added to project $feature_id.";
				}

			}else{
				// Dataset already exists in another project
				header("Dataset $datasetid already exists in another project.", true, 200);
				$data["Error"] = "Dataset $datasetid already exists in another project.";
			}

			// Restore original userpkey if it was swapped
			if(isset($originalPkey)){
				$this->setuserpkey($originalPkey);
			}

			return $data;

		}else{
			// Dataset not found
			header("Bad Request", true, 404);
			$data["Error"] = "Dataset $datasetid not found.";
			return $data;
		}
	}

	public function deleteProjectDatasets($project_id){
		$project_id = $this->nodeId($project_id);

		// Mirror sample removal BEFORE the bulk Neo4j delete (spots still
		// exist). Without this the project's datasets' mirrored samples orphan.
		require_once __DIR__ . '/lib/sample_sync.php';
		field_sample_sync_remove_project($this->db, $this->neodb, $project_id, $this->userpkey);

		// StraboSearch live-sync (§5.3): drop the project's whole Field index
		// slice (spots + images + hosted sample fan-out rows).
		require_once __DIR__ . '/lib/search_sync.php';
		field_search_sync_remove_project($this->db, $project_id, $this->userpkey);

		//need to delete dataset and all spots beneath it too
		$this->deleteSpotsInBatches("match (p:Project)-[:HAS_DATASET]-(d)-[:HAS_SPOT]->(sp:Spot) where p.userpkey=$this->userpkey and p.id=".(int)$project_id);
		$this->neodb->query("optional match ()-[r:IS_RELATED_TO {projectid:$project_id,userpkey:$this->userpkey}]-(), ()-[rr:IS_TAGGED {projectid:$project_id,userpkey:$this->userpkey}]-() delete r,rr;");
		$this->neodb->query("match (p:Project)
						where p.userpkey=$this->userpkey and p.id=$project_id
						optional match (u)-[ur:HAS_PROJECT]->(p)
						optional match (p)-[pr]->(pof:Relationship)
						optional match (p)-[prr]->(pru:RockUnit)
						optional match (p)-[rt]->(t:Tag)
						OPTIONAL MATCH (p)-[hdr:HAS_DATASET]-(d)
						optional match (d)-[dsetr:HAS_SPOT]->(sp:Spot)
						optional match (spat)-[orrr:RTREE_REFERENCE]->(sp)
						optional match (sp)-[hir:HAS_IMAGE]->(img:Image)
						optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)
						optional match (sp)-[or:HAS_ORIENTATION]->(o:Orientation)-[aor:HAS_ASSOCIATED_ORIENTATION]->(ao:Orientation)
						optional match (sp)-[rur:HAS_ROCK_UNIT]->(ru:RockUnit)
						optional match (sp)-[htr:HAS_TRACE]->(trace:Trace)
						optional match (sp)-[sr:HAS_SAMPLE]->(s:Sample)
						optional match (sp)-[ofr:HAS_OTHER_FEATURE]->(of:OtherFeature)
						optional match (sp)-[tdr:HAS_3D_STRUCTURE]->(td:_3DStructure)
						optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)
						optional match (sp)-[ir:HAS_INFERENCE]->(i:Inference)-[rr:HAS_RELATIONSHIP]->(r:Relationship)
						delete rr,r,ir,i,tdr,td,ofr,of,sr,s,htr,trace,rur,ru,aor,ao,or,o,hir,img,orrr,dsetr,sp,hdr,d

						");

	}

	public function getPolygonSpots($polygon){

		//get the features from neo4j
		$querystring = "START n = node:strabospot(\\\"withinWKTGeometry:POLYGON(($polygon))\\\") MATCH (n:Feature) return n limit 10;";
		$json = $this->getFeatureCollection($querystring);
		return $json;

	}

	public function fixGeometry($image_id,$data){

		//find image with id
		$features = $data['features'];
		foreach($features as $f){

			foreach($f['properties']['images'] as $i){
				if($i['id']==$image_id){
					$geometry = $f['geometry'];
					$image_basemap = $f['properties']['image_basemap'];
				}
			}
		}

		if($image_basemap==""){
			return $geometry;
		}else{
			return $this->fixGeometry($image_basemap,$data);
		}

	}

	public function fixJSONCoords($data){

		//fixed WKT elements, with non-pixel coordinates.

		if($data!=""){
			$newdata = array();
			$newdata['type']="FeatureCollection";
			$newdata['features']=array();

			foreach($data['features'] as $f){

				if($f['properties']['image_basemap']!=""){

					$f['geometry']=$this->fixGeometry($f['properties']['image_basemap'],$data);

				}

				$newdata['features'][]=$f;

			}

			return $newdata;
		}

	}

	/**
	 * Get image timestamp - supports direct ownership and collaborative access
	 *
	 * @param int $feature_id Image ID
	 * @return mixed Modified timestamp or null if not found/not accessible
	 */
	public function getImageTimestamp($feature_id){
		$feature_id = $this->nodeId($feature_id);

		// First try direct ownership
		$querystring = "MATCH (n:Image) WHERE n.id = $feature_id and n.userpkey = $this->userpkey RETURN n.modified_timestamp;";
		$modified_timestamp = $this->neodb->get_var($querystring);

		// If not found, check collaboration access
		if($modified_timestamp == "" || $modified_timestamp === null){
			$imageInfo = $this->neodb->getNode("
				MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(n:Image)
				WHERE n.id = $feature_id
				RETURN n.modified_timestamp as timestamp, p.id as projectId, p.userpkey as ownerPkey
				LIMIT 1
			");

			if(!empty($imageInfo) && isset($imageInfo['projectId'])){
				$collab = $this->db->get_row_prepared(
					"SELECT * FROM collaborators
					 WHERE strabo_project_id = $1
					 AND project_owner_user_pkey = $2
					 AND collaborator_user_pkey = $3
					 AND accepted = true AND disabled = false",
					array($imageInfo['projectId'], $imageInfo['ownerPkey'], $this->userpkey)
				);

				if($collab){
					$modified_timestamp = $imageInfo['timestamp'];
				}
			}
		}

		return $modified_timestamp;

	}

	/**
	 * Find image file - supports direct ownership and collaborative access
	 *
	 * @param int $feature_id Image ID
	 * @return bool True if image file exists and user has access
	 */
	public function findImageFile($feature_id){
		$feature_id = $this->nodeId($feature_id);

		// First try direct ownership
		$querystring = "MATCH (n:Image) WHERE n.id = $feature_id and n.userpkey = $this->userpkey RETURN n.filename;";
		$filename = $this->neodb->get_var($querystring);

		// If not found, check collaboration access
		if($filename == "" || $filename === null){
			$imageInfo = $this->neodb->getNode("
				MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(n:Image)
				WHERE n.id = $feature_id
				RETURN n.filename as filename, p.id as projectId, p.userpkey as ownerPkey
				LIMIT 1
			");

			if(!empty($imageInfo) && isset($imageInfo['projectId'])){
				$collab = $this->db->get_row_prepared(
					"SELECT * FROM collaborators
					 WHERE strabo_project_id = $1
					 AND project_owner_user_pkey = $2
					 AND collaborator_user_pkey = $3
					 AND accepted = true AND disabled = false",
					array($imageInfo['projectId'], $imageInfo['ownerPkey'], $this->userpkey)
				);

				if($collab){
					$filename = $imageInfo['filename'];
				}
			}
		}

		if($filename!="" && file_exists("/srv/app/www/dbimages/$filename")){
			return true;
		}else{
			return false;
		}

	}

	public function findImageFiles($indata){

		if(!is_array($indata)){
			$data = new stdClass();
			$data->Error = "Invalid data provided. (Not array)";
		}else{
			$data = array();
			foreach($indata as $feature_id){

				$feature_id = (int) $feature_id;

				if($feature_id != ""){

					$querystring = "MATCH (n:Image) WHERE n.id = $feature_id RETURN n.filename;";

					$filename = $this->neodb->get_var($querystring);

					if($filename!="" && file_exists("/srv/app/www/dbimages/$filename")){
					}else{
						$data[] = (string) $feature_id;
					}

				}

			}
		}

		return $data;
	}

	public function getProjectImages($projectid){
		if($projectid){
			$images = $this->neodb->get_results("match (p:Project {id:$projectid,userpkey:$this->userpkey})-[:HAS_DATASET]->(d:Dataset)-[r:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(i:Image) return i;");
		}

		return $images;
	}

	public function getImageFiles($datasetid){
		$datasetid = $this->nodeId($datasetid);

		$out = array();
		//$images = $this->neodb->get_results("match (d:Dataset {id:$datasetid,userpkey:$this->userpkey})-[r:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(i:Image) return i;");
		$images = $this->neodb->get_results("match (d:Dataset {id:$datasetid})-[r:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(i:Image) return i;");
		foreach($images as $image){
			$i=$image->get("i");
			$i=(object)$i->values();
			$modified_timestamp = $i->modified_timestamp;
			if($modified_timestamp == "") $modified_timestamp = 1437598682;
			if($i->filename != ""){
				$out[] = array($i->id, $i->filename, $modified_timestamp);
			}
		}

		return $out;
	}

	public function fixImageFileNames($filenames){

		foreach($filenames as $f){
			$imageid = $f[0];
			$filename = $f[1];
			$modified_timestamp = $f[2];
			//$this->neodb->query("match (i:Image {id:$imageid, userpkey:$this->userpkey}) set i.filename='$filename', i.modified_timestamp = $modified_timestamp"); 20251205
			$this->neodb->query("match (i:Image {id:$imageid}) set i.filename='$filename', i.modified_timestamp = $modified_timestamp");
		}
	}

	public function switchVersion($uuid){ //switches project to saved version

		if(!preg_match('/^[A-Za-z0-9\-]+\z/', (string)$uuid)) return false;

		if(file_exists("/srv/app/www/versions/$uuid")){

			$row=$this->db->get_row("select * from versions where uuid='$uuid' and userpkey=$this->userpkey");
			$projectid = $row->projectid;

			if($projectid!=""){

				// Check if user is collaborating on any project with this ID
				// Prevents collision where user restores their own project while
				// collaborating on someone else's project with the same ID
				$isCollaborating = $this->db->get_var_prepared(
					"SELECT COUNT(*) FROM collaborators
					 WHERE strabo_project_id = $1
					 AND collaborator_user_pkey = $2
					 AND accepted = true
					 AND disabled = false",
					array($projectid, $this->userpkey)
				);

				if($isCollaborating > 0){
					return (object)[
						'Error' => "Cannot restore project: you are collaborating on a project with ID $projectid. Leave the collaboration first to restore your own version."
					];
				}

				// In someone else's research group: a restore would take the group's
				// newer work out of the project.
				require_once __DIR__ . '/../researchgroups/lib/RgField.php';
				$inGroup = RgField::groupOf($this->db, $this->userpkey, (int)$projectid);
				if($inGroup !== null && $inGroup['owner_pkey'] !== (int)$this->userpkey){
					return (object)[
						'Error' => 'This project is in the research group "' . $inGroup['name'] . '", where others work in it, so an older version cannot be restored. Take it out of the group first, on the group\'s page (My Research Groups).'
					];
				}

				// Read the version before anything is deleted: a file that cannot
				// be read must not cost the live project.
				$json = file_get_contents("/srv/app/www/versions/$uuid");
				$json = $json === false ? false : @gzdecode($json);
				$project = $json === false ? null : json_decode($json);
				if(!is_object($project) || !isset($project->id)){
					return false;
				}

				//log usage here
				$this->db->query("	insert into verlog (userpkey, dateactivated, projectid, uuid)
												values ($this->userpkey, now(), '$projectid', '$uuid')
								");

				//first, delete project
				$this->deleteProject($projectid);
				$this->deletePGProject($projectid);

				$datasets = $project->versiondatasets ?? array();

				unset($project->versiondatasets);
				unset($project->self);

				// What the version holds was put back on purpose: a delete recorded
				// for it (field_deletions) must not take it out again, now or at the
				// next upload. Deletes of anything the version does not hold stay.
				$this->forgetDeletesOfVersion($project, $datasets, $this->userpkey);

				// The restore is a change made now. With the version's own times an
				// app takes the restored copy for an old one: the older copies on
				// devices win over it at their next upload and undo the restore.
				$restoredat = (int)round(microtime(true) * 1000);
				$project->modified_timestamp = $restoredat;

				//insert project here
				$projectjson = json_encode($project);
				$pdata = $this->insertProject($projectjson);

				foreach($datasets as $dataset){

					$spots = $dataset->versionspots->features;

					$spots=$this->fixIncomingBasemaps($spots);

					unset($dataset->versionspots);
					unset($dataset->self);
					$datasetid=$dataset->id;
					$dataset->modified_timestamp = $restoredat;
					$datasetjson = json_encode($dataset);

					//insert dataset here
					// When restoring from version, use existing created_by from JSON if present,
					// otherwise default to current user (who is restoring their own project)
					$datasetdata = $this->insertDataset($datasetjson, null, $this->userpkey);

					$this->addDatasetToProject($projectid,$datasetid,"HAS_DATASET");

					$this->setSampleSyncContext($projectid, $datasetid);

					// StraboSearch live-sync (§5.3.4): suppress per-spot
					// touches during the restore loop; one batch sync per
					// dataset below (also covers the inline Image createNode
					// above, which bypasses insertImage).
					require_once __DIR__ . '/lib/search_sync.php';
					field_search_sync_suppress();

					//loop over spots and put in images first, then spot
					foreach($spots as $spot){

						unset($spot->properties->self);

						if($spot->properties->images){
							foreach($spot->properties->images as $i){

								unset($i->self);

								$imageid = $i->id;

								$filename = $this->db->get_var("select nextval('image_seq')");
								$imagesha1 = sha1_file("/srv/app/www/versions/images/$imageid");

								$i->userpkey=$this->userpkey;
								$i->origfilename = "image.jpeg";
								$i->imagesha1 = $imagesha1;
								$i->filename = "$filename";

								$imagejson=json_encode($i);
								$newid = $this->neodb->createNode($imagejson,"Image");

								copy("/srv/app/www/versions/images/$imageid","/srv/app/www/dbimages/$filename");

							}
						}

						$spotid = $spot->properties->id;
						$spot->properties->modified_timestamp = $restoredat;

						$spotjson = json_encode($spot);
						$this->insertSpot($spotjson);

						$this->addSpotToDataset($datasetid,$spotid);

					}

					$this->clearSampleSyncContext();

					//$this->buildDatasetRelationships($datasetid); 20251205
					$this->setDatasetCenter($datasetid);
					$this->setProjectCenter($projectid);
					$this->buildPgDataset($datasetid);

					// StraboSearch live-sync (§5.3.4): end-of-dataset batch
					// sync, mirroring the buildPgDataset precedent.
					field_search_sync_resume();
					field_search_sync_dataset($this->db, $this->neodb, $datasetid, $this->userpkey);
				}

			}else{
				return false;
			}

		}else{
			return false;
		}

		return true;

	}

	public function createVersion($projectid){ //creates a version of a project for backup purposes
		$projectid = $this->nodeId($projectid);

		$project = $this->getProject($projectid);

		$projectname = pg_escape_string($project->description->project_name);

		$spotcount = 0;

		if($project){

			//first, copy over images
			$images = $this->getProjectImages($projectid);

			if(!empty($images)){
				foreach ($images as $image){
					$i=$image->get("i");
					$i=(object)$i->values();

					$id = $i->id;
					$filename = $i->filename;

					if(!file_exists("/srv/app/www/versions/images/$id")){
						copy("/srv/app/www/dbimages/$filename","/srv/app/www/versions/images/$id");
					}
				}
			}

			$datasetnum=0;
			$datasets = $this->getProjectDatasets($projectid);
			$datasets = $datasets['datasets'] ?? array();

			$datasetcount=count($datasets);

			foreach($datasets as $d){

				$spots = $this->getDatasetSpots($d['id']);

				$spotcount=$spotcount+count($spots['features'] ?? array());

				if($spots){
					$datasets[$datasetnum]["versionspots"]=$spots;
				}

				$datasetnum++;

			}

			$project->versiondatasets=$datasets;

			$project = json_encode($project,JSON_PRETTY_PRINT);

			$project = gzencode($project);

			$uuid = $this->uuid->v4();

			file_put_contents ("/srv/app/www/versions/$uuid", $project);

			$this->db->query("	insert into versions (	projectid,
														datecreated,
														uuid,
														userpkey,
														projectname,
														spotcount,
														datasetcount
													)values(
														'$projectid',
														now(),
														'$uuid',
														$this->userpkey,
														'$projectname',
														$spotcount,
														$datasetcount
													)
			");

			return $uuid;

		}else{

			return false;

		}

	}

	/**
	 * A version of the project as it is now, before a change by the web app (which sends every edit as
	 * its own request). $this->userpkey must be the project's owner. Saves one
	 * - at the first change after a website sign-in (table vprojects, filled there), as it always did;
	 * - unless the project's last version was saved here, less than WEB_VERSION_MINUTES ago. Any other
	 *   version since (an upload from a device saves one) means the project holds more than that copy.
	 * $spotid: a spot about to be deleted or moved. It must then stand in that last version exactly as
	 * it is now, in the same dataset, or a new one is saved: a deleted spot can always be brought back.
	 */
	const WEB_VERSION_MINUTES = 10;

	public function createVersionBeforeWebEdit($projectid, $spotid = null){
		if(!preg_match('/^[0-9]{1,18}$/', (string)$projectid)) return false;
		$owner = array((string)$projectid, (int)$this->userpkey);

		$signedin = (int)$this->db->get_var_prepared("SELECT count(*) FROM vprojects WHERE projectid = $1 AND userpkey = $2", $owner);
		if($signedin === 0){
			$last = $this->db->get_row_prepared("SELECT uuid, origin, (datecreated > now() - interval '".self::WEB_VERSION_MINUTES." minutes') AS recent FROM versions WHERE projectid = $1 AND userpkey = $2 ORDER BY pkey DESC LIMIT 1", $owner);
			if($last && $last->origin === 'web' && ($last->recent === 't' || $last->recent === true)
				&& ($spotid === null || $this->versionHoldsSpot($last->uuid, $spotid))) return false;
		}

		if(!$this->projectExists((int)$projectid)) return false;
		$uuid = $this->createVersion($projectid);
		if(!$uuid) return false;
		$this->db->prepare_query("UPDATE versions SET origin = 'web' WHERE uuid = $1 AND userpkey = $2", array($uuid, (int)$this->userpkey));
		if($signedin > 0) $this->db->prepare_query("DELETE FROM vprojects WHERE projectid = $1 AND userpkey = $2", $owner);
		return $uuid;
	}

	// Does this version hold the spot exactly as it is now, in every dataset it is in now?
	private function versionHoldsSpot($uuid, $spotid){
		$path = "/srv/app/www/versions/$uuid";
		if(!preg_match('/^[0-9]{1,18}$/', (string)$spotid) || !is_file($path)) return false;
		$spotid = (int)$spotid;
		$u = (int)$this->userpkey;
		$now = $this->getFeatureCollection("match (s:Spot) where s.id = $spotid and s.userpkey = $u optional match (s)-[:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;");
		if(empty($now['features'])) return true;   // no such spot: nothing to lose
		$now = json_decode(json_encode($now['features'][0]), true);

		$version = json_decode((string)@gzdecode((string)file_get_contents($path)), true);
		$held = array();
		foreach(($version['versiondatasets'] ?? array()) as $d){
			foreach(($d['versionspots']['features'] ?? array()) as $f){
				if((string)($f['properties']['id'] ?? '') === (string)$spotid && $f == $now) $held[(string)$d['id']] = true;
			}
		}
		if(!$held) return false;
		foreach(($this->neodb->get_results("match (d:Dataset {userpkey: $u})-[:HAS_SPOT]->(s:Spot) where s.id = $spotid and s.userpkey = $u return d.id as id") ?: array()) as $r){
			if(!isset($held[(string)$r->value('id')])) return false;
		}
		return true;
	}

	// The spots drawn on a photo (image basemap), as features. They can sit in another dataset than the
	// photo. $datasetids "1,2": those of the projects holding these datasets; "" = any of this user's.
	public function getImageBasemapSpots($imageid, $datasetids = ""){
		$imageid = (int)$imageid;
		$u = (int)$this->userpkey;
		$ids = $this->intIdList($datasetids);
		if($ids != "" && $ids != "0"){
			$match = "match (p:Project {userpkey: $u})-[:HAS_DATASET]->(a:Dataset {userpkey: $u}) where a.id in [$ids] with distinct p match (p)-[:HAS_DATASET]->(d:Dataset {userpkey: $u})-[:HAS_SPOT]->(s:Spot)";
		}elseif((string)$datasetids !== ""){
			return array();
		}else{
			$match = "match (d:Dataset {userpkey: $u})-[:HAS_SPOT]->(s:Spot)";
		}
		$found = $this->getFeatureCollection("$match where s.image_basemap = $imageid with distinct s optional match (s)-[:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i order by s.id;");
		return $found['features'] ?? array();
	}

	public function setProjectCenter($projectid, $ownerPkey = null){
		$projectid = $this->nodeId($projectid);
		//gathers geometries for project and calculates center
		// $ownerPkey: when collaborating, pass the project owner's pkey; defaults to current user
		$ownerPkey = (int)($ownerPkey ?? $this->userpkey);
		// Both ids are interpolated into Cypher and SQL below. An empty or non-numeric project id
		// (e.g. a lookup that found nothing) used to build invalid Cypher and fatal the request.
		if(!preg_match('/^[0-9]{1,20}$/', trim((string)$projectid)) || $ownerPkey <= 0){
			return;
		}
		$projectid = (int)$projectid;

		$pointarray = array();

		$rows = $this->neodb->get_results("match (p:Project {id:$projectid, userpkey:$ownerPkey})-[HAS_DATASET]->(d:Dataset)-[HAS_SPOT]->(s:Spot) return s");

		foreach($rows as $row){

			$s=$row->get("s");
			$s=$s->values();

			$wkt = $s['wkt'];
			$strat_section_id = $s['strat_section_id'];
			$image_basemap = $s['image_basemap'];

			if($wkt!="" && $strat_section_id=="" && $image_basemap==""){

				$mywkt = geoPHP::load($wkt,"wkt");
				$centroid = $mywkt->centroid();
				$out = $centroid->out("wkt");
				$out = str_replace("POINT ","",$out);
				$pointarray[]=$out;

			}

		}

		$allpoints = implode(", ",$pointarray);

		if($allpoints!=""){

			$allpoints = "MultiPoint($allpoints)";

			$mywkt = geoPHP::load($allpoints,"wkt");
			$centroid = $mywkt->centroid();
			$center = $centroid->out("wkt");

			if($center!=""){
				$this->neodb->query("match (p:Project {id:$projectid, userpkey:$ownerPkey}) set p.centroid='$center'");
				$this->db->query("update project set location = ST_GeomFromText('$center') where strabo_project_id = '$projectid' and user_pkey = $ownerPkey");
			}

		}

	}

	public function setDatasetCenter($datasetid, $ownerPkey = null){
		$datasetid = $this->nodeId($datasetid);
		// $ownerPkey: when collaborating, pass the project owner's pkey; defaults to current user
		$ownerPkey = $ownerPkey ?? $this->userpkey;

		$pointarray = array();

		$rows = $this->neodb->get_results("match (d:Dataset {id:$datasetid, userpkey:$ownerPkey})-[HAS_SPOT]->(s:Spot) return s");

		foreach($rows as $row){

			$s=$row->get("s");
			$s=$s->values();

			$wkt = $s['wkt'];
			$strat_section_id = $s['strat_section_id'];
			$image_basemap = $s['image_basemap'];

			if($wkt!="" && $strat_section_id=="" && $image_basemap==""){

				$mywkt = geoPHP::load($wkt,"wkt");
				$centroid = $mywkt->centroid();
				$out = $centroid->out("wkt");
				$out = str_replace("POINT ","",$out);
				$pointarray[]=$out;

			}

		}

		$allpoints = implode(", ",$pointarray);

		if($allpoints!=""){

			$allpoints = "MultiPoint($allpoints)";

			$mywkt = geoPHP::load($allpoints,"wkt");
			$centroid = $mywkt->centroid();
			$center = $centroid->out("wkt");

			if($center!=""){
				$this->neodb->query("match (d:Dataset {id:$datasetid, userpkey:$ownerPkey}) set d.centroid='$center'");
				$this->db->query("update dataset set location = ST_GeomFromText('$center') where strabo_dataset_id = '$datasetid' and user_pkey = $ownerPkey");
			}

		}

	}

	public function buildPgProject($projectid, $ownerPkey = null){
		// Insert/update the Postgres `project` row from current Neo4j state.
		// Runs on every project upload (including empty projects with no spots),
		// which is what the collaboration flow needs to find the project in PG.
		// $ownerPkey: pass the project owner's pkey when collaborating; defaults to current user.

		$thisuserpkey = $ownerPkey ?? $this->userpkey;

		// Serialize with other rebuilds of this project: two first uploads at once both saw no row
		// and both inserted one (duplicate project rows in search). Same lock pattern as buildPgDataset.
		$lockkey = pg_escape_string("strabo_pg_project:$thisuserpkey:$projectid");
		$this->db->query("select pg_advisory_lock(hashtext('$lockkey'))");
		try{
			$this->buildPgProjectUnlocked($projectid, $thisuserpkey);
		}finally{
			$this->db->query("select pg_advisory_unlock(hashtext('$lockkey'))");
		}
	}

	private function buildPgProjectUnlocked($projectid, $thisuserpkey){
		$projectid = $this->nodeId($projectid);

		$userrow = $this->db->get_row("select * from users where pkey = $thisuserpkey");
		if(!$userrow){
			return;
		}
		$firstname = pg_escape_string($userrow->firstname);
		$lastname  = pg_escape_string($userrow->lastname);

		$neo_project = (object)$this->neodb->getNode("match (p:Project {id:$projectid, userpkey:$thisuserpkey}) return p limit 1");
		if(empty($neo_project->id)){
			return;
		}

		$strabo_project_id = $neo_project->id;
		$project_name = pg_escape_string($neo_project->desc_project_name);
		$notes = pg_escape_string($neo_project->desc_notes);

		$ispublic = "false";
		$prefs = $neo_project->preferences;
		if($prefs != ""){
			$prefs = json_decode($prefs);
			if($prefs->public){
				$ispublic = "true";
			}
		}
		if($neo_project->public == 1){
			$ispublic = "true";
		}

		$projectkeywords = "";
		$projectkeywords .= " ".$project_name;
		$projectkeywords .= " ".$notes;
		$projectkeywords .= " ".$firstname;
		$projectkeywords .= " ".$lastname;

		if($projectkeywords!=""){
			$projectvectors = "to_tsvector('$projectkeywords')";
		}else{
			$projectvectors = "null";
		}

		$pg_project = $this->db->get_row("select project_pkey from project where strabo_project_id='$strabo_project_id' and user_pkey = $thisuserpkey limit 1");

		if($pg_project && $pg_project->project_pkey != ""){
			// Refresh name, public flag, notes, vectors. Location is owned by
			// setProjectCenter — leave it alone so we don't wipe a good centroid
			// from a re-upload that has no spots.
			$this->db->query("update project set
									project_name = '$project_name',
									ispublic = $ispublic,
									notes = '$notes',
									keywords = $projectvectors,
									last_modified = now()
								where strabo_project_id = '$strabo_project_id'
								  and user_pkey = $thisuserpkey");
		}else{
			$project_pkey = $this->db->get_var("select nextval('project_project_pkey_seq')");

			$project_location = trim($neo_project->centroid);
			if($project_location!=""){
				$project_location = "ST_GeomFromText('$project_location')";
			}else{
				$project_location = "null";
			}

			$this->db->query("insert into project values
									(	$project_pkey,
										$thisuserpkey,
										'$project_name',
										'$strabo_project_id',
										$ispublic,
										$project_location,
										now(),
										'$notes',
										$projectvectors
									)
								");
		}
	}

	public function buildPgDataset($datasetid, $ownerPkey = null){
		// $ownerPkey: when collaborating, pass the project owner's pkey; defaults to current user

		// Rebuilds of one dataset must not overlap: each one deletes the dataset row (spots cascade)
		// and re-inserts it, so concurrent rebuilds (the web app posts one spot per edit, several per
		// 100 ms) deleted each other's rows (spot_dataset_fkey errors) or left duplicate dataset rows.
		// A session-level advisory lock serializes them without a transaction, so one bad spot insert
		// still only skips that spot. The lock is released here, or when the connection closes.
		$thisuserpkey = $ownerPkey ?? $this->userpkey;
		$lockkey = pg_escape_string("strabo_pg_dataset:$thisuserpkey:$datasetid");
		$this->db->query("select pg_advisory_lock(hashtext('$lockkey'))");
		try{
			$this->buildPgDatasetUnlocked($datasetid, $thisuserpkey);
		}finally{
			$this->db->query("select pg_advisory_unlock(hashtext('$lockkey'))");
		}
	}

	private function buildPgDatasetUnlocked($datasetid, $thisuserpkey){
		$datasetid = $this->nodeId($datasetid);

		//add neo4j dataset to postgres for search

		$userrow = $this->db->get_row("select * from users where pkey = $thisuserpkey");
		$firstname = pg_escape_string($userrow->firstname);
		$lastname = pg_escape_string($userrow->lastname);

		$neo_project = (object)$this->neodb->getNode("match (p:Project {userpkey:$thisuserpkey})-[HAS_DATASET]->(d:Dataset {id:$datasetid})-[HAS_SPOT]->(s:Spot) WHERE EXISTS(s.wkt) AND EXISTS(p.centroid)  return p limit 1");

		$projectid = $neo_project->id;

		$tags = $neo_project->json_tags;
		if($tags!=""){
			$tags = json_decode($tags);
		}

		//$this->logToFile($tags, "TAGS HERE!!!");

		$project_public = "false";

		$prefs = $neo_project->preferences;
		if($prefs != ""){
			$prefs = json_decode($prefs);
			if($prefs->public){
				$project_public = "true";
			}
		}

		if($projectid){
			// Make sure the PG project row exists & is current before we hang a
			// dataset off it. buildPgProject handles both insert and update paths.
			$this->buildPgProject($projectid, $thisuserpkey);

			$pg_project = $this->db->get_row("select project_pkey, project_name from project where strabo_project_id='$projectid' and user_pkey = $thisuserpkey limit 1");

			$project_pkey = $pg_project->project_pkey;
			$project_name = $pg_project->project_name;

			//OK, now we have project and project_pkey... let's move on to dataset
			//first, delete existing.
			$this->db->query("delete from dataset where user_pkey = $thisuserpkey and strabo_dataset_id = '$datasetid'");

			//get dataset from neo4j
			$neo_dataset = (object)$this->neodb->getNode("match (p:Project {userpkey:$thisuserpkey})-[HAS_DATASET]->(d:Dataset {id:$datasetid}) return d limit 1");

			$dataset_pkey = $this->db->get_var("select nextval('dataset_dataset_pkey_seq')");
			$dataset_name = pg_escape_string($neo_dataset->name);
			$strabo_dataset_id = $neo_dataset->id;
			$dataset_location = trim($neo_dataset->centroid);

			if($dataset_location!=""){
				$dataset_location = "ST_GeomFromText('$dataset_location')";
			}else{
				$dataset_location = "null";
			}

			$this->db->query("insert into dataset values
						(	$dataset_pkey,
							$project_pkey,
							$thisuserpkey,
							'$dataset_name',
							'$strabo_dataset_id',
							$dataset_location
						)
					");

			//now get spots for this dataset
			$querystring = "match (a:Dataset)-[r:HAS_SPOT]->(s:Spot) where a.userpkey=$thisuserpkey and a.id=$datasetid optional match (s)-[c:HAS_IMAGE]-(i:Image) with s, collect(i) as i RETURN s,i;";
			$json = $this->getPGFeatureCollection($querystring);

			$spots = $json['features'];

			foreach($spots as $spot){
				$strabo_spot_id = $this->nodeId($spot['properties']['id']);

				//need to set location from wkt instead??????????????????????????

				if($spot['geometry']->type!=""){
					$locjson = json_encode($spot['geometry']);
					$mywkt=geoPHP::load($locjson,"json");
					$spotlocation = $mywkt->out('wkt');
					$spotlocation = "ST_GeomFromText('$spotlocation')";
				}else{
					$spotlocation="null";
				}

				//check for strat_section_id
				$strat_section_id = $spot['properties']['strat_section_id'];


				
				if($spotlocation == null || $strat_section_id == "foo"){

					//don't put these in

				}else{

					$rwg="";
					$micro_exists = "FALSE";
					$orientation_exists = "FALSE";
					$sample_exists = "FALSE";
					$strat_exists = "FALSE";

					if($spot['properties']['sed']) $strat_exists = "TRUE";
					if($spot['properties']['samples']) $sample_exists = "TRUE";
					if($spot['properties']['orientation_data']) $orientation_exists = "TRUE";
					if($spot['properties']['microstructure_data']) $micro_exists = "TRUE";

					$geotype = pg_escape_string(strtolower((string)$spot['geometry']->type));

					$rwg = $spot['real_world_geometry'];
					if($rwg!=""){
						$rwg = pg_escape_string(json_encode($spot['real_world_geometry']));
					}

					unset($spot['real_world_geometry']);

					$spotjson = json_encode($spot, JSON_PRETTY_PRINT);
					$spotjson = pg_escape_string($spotjson);

					$spotunixtime = (int)substr((string)$strabo_spot_id, 0, 10);

					$properties = (object)$spot['properties'];

					$keywords = $this->getKeywords($spot['properties']);

					//now add tags to keywords
					if($tags){
						foreach($tags as $tag){
							foreach($tag->spots as $tagspotid){
								if($tagspotid == $strabo_spot_id){
									foreach($tag as $key=>$value){
										if($key!="id" && $key!="spots"){
											if(is_array($value)){
												foreach($value as $valpart){
													$keywords .= " ".$valpart;
												}
											}elseif(is_object($value)){

											}else{
												$keywords .= " ".$value;
											}
										}
									}
								}
							}
						}
					}

					$keywords .= " ".$project_name;
					$keywords .= " ".$dataset_name;
					$keywords .= " ".$notes;

					$keywords = trim($keywords);
					$keywords = pg_escape_string($keywords);

					if($keywords!=""){
						$vectors = "to_tsvector('$keywords')";
					}else{
						$vectors = "null";
					}

					$spot_pkey = $this->db->get_var("select nextval('spot_spot_pkey_seq')");

					//Need to add flag here if spot has rosetta tag 20241105

					$hasRosetta = "false";

					

					foreach($tags as $tag){
						if($tag->type == "rosetta"){
							if(in_array($strabo_spot_id, $tag->spots ?? array())) $hasRosetta = "true";
						}
					}

					$query ="insert into spot values (	$spot_pkey,
																$dataset_pkey,
																$project_pkey,
																$thisuserpkey,
																$micro_exists,
																$orientation_exists,
																$sample_exists,
																$strat_exists,
																TO_TIMESTAMP($spotunixtime),
																$vectors,
																'$spotjson',
																'$strabo_spot_id',
																'$rwg',
																'$geotype',
																$spotlocation,
																$hasRosetta
															)";

					$this->db->query($query);







/*
	public function recordsToFeatureData($records){

		if(count($records)>0){

			foreach($records as $record){
				unset($res);
				$res = new stdClass();
				unset($row);
				unset($imagearray);
				$s=$record->get("s");
				$s=$s->values();
				$row[0]=(object)$s;
				$images=$record->get("i");
				if(count($images)>0){
					foreach($images as $i){
						$i=(object)$i->values();
						$imagearray[]=$i;
					}
				}
				$row[1]=$imagearray;
				$res->row=$row;
				$results[]=$res;
			}

			return $results;

		}else{

			return null;

		}

	}
*/







					//Put in strat_section if we need to:
					
					if($spotlocation != ""){
						if($spot['properties']['sed']->strat_section != ""){
							$neorow = $this->neodb->getRecord("match (s:Spot) where s.id = $strabo_spot_id return s limit 1");
							$neorow = (object)$neorow->get('s')->values();
							
							if($neorow->sed!=""){
								$sed = (object)json_decode($neorow->sed);
								if($sed->strat_section != ""){
	
									$count = $this->db->get_var("select count(*) from strat_sections where spot_pkey = $spot_pkey");
									if($count == 0){
										$json = pg_escape_string(json_encode($neorow,JSON_PRETTY_PRINT));
										$this->db->query("insert into strat_sections (spot_pkey, json, location, strabo_spot_id) values ($spot_pkey, '$json', $spotlocation, '$strabo_spot_id')");
									}	
								}
							}
						}
					}








					//Now, check for images and put in
					if($properties->images){
						$images = $properties->images;
						foreach($images as $image){
							$image_pkey = $this->db->get_var("select nextval('image_image_pkey_seq')");
							$image_type = pg_escape_string((string)$image['image_type']);
							$strabo_image_id = pg_escape_string((string)$image['id']);

							$image_title = pg_escape_string($image['title']);
							$image_caption = pg_escape_string($image['caption']);

							//Also put in image title and caption here 20241105

							$imagequery = "insert into image values (	$image_pkey,
														$spot_pkey,
														$dataset_pkey,
														$project_pkey,
														$thisuserpkey,
														'$image_type',
														'$strabo_image_id',
														'$image_title',
														'$image_caption'
														)";

							$this->db->query($imagequery);
						}
					}

					//Now, check for images and put in
					if($properties->samples){
						$samples = $properties->samples;

						foreach($samples as $sample){
							$sample_pkey = $this->db->get_var("select nextval('sample_sample_pkey_seq')");
							$sample_id = pg_escape_string($sample->label); //sample_id_name
							if($sample_id==""){
								$sample_id = pg_escape_string($sample->label);
							}
							$rock_type = pg_escape_string((string)$sample->material_type);
							$strabo_sample_id = pg_escape_string($sample->id);

							$sample_query = "insert into sample values (	$sample_pkey,
																			$spot_pkey,
																			$dataset_pkey,
																			$project_pkey,
																			$thisuserpkey,
																			'$sample_id',
																			'$rock_type',
																			'$strabo_sample_id'
																		)";
							$this->db->query($sample_query);
						}
					}

					//Now check for rock type and metamorphic facies

					foreach($tags as $tag){
						foreach($tag->spots as $thisspotnum){

							if($thisspotnum == $strabo_spot_id){

								$saverocktype = "";
								$savemetamorphic = "";
								if($tag->rock_type!=""){
									$rock_type = $tag->rock_type;
									if($rock_type=="igneous"){
										$saverocktype="igneous";
										if($tag->igneous_rock_class!="") $saverocktype.=":".$tag->igneous_rock_class;
										if($tag->plutonic_rock_types!="") $saverocktype.=":".$tag->plutonic_rock_types;
									}elseif($rock_type=="metamorphic"){
										$saverocktype="metamorphic";
										if($tag->metamorphic_rock_types!="") $saverocktype.=":".$tag->metamorphic_rock_types;
										if($tag->metamorphic_grade!="") $savemetamorphic = $tag->metamorphic_grade;
									}elseif($rock_type=="sedimentary"){
										$saverocktype="sedimentary";
										if($tag->sedimentary_rock_type!="") $saverocktype.=":".$tag->sedimentary_rock_type;
									}elseif($rock_type=="sediment"){
										$saverocktype="sediment";
										if($tag->sediment_type!="") $saverocktype.=":".$tag->sediment_type;
									}
								}

								$saverocktype = pg_escape_string($saverocktype);
								$savemetamorphic = pg_escape_string((string)$savemetamorphic);
								if($saverocktype!=""){
									$this->db->query("
											insert into rock_type (
																	spot_pkey,
																	dataset_pkey,
																	project_pkey,
																	user_pkey,
																	strabo_rock_type,
																	metamorphic_facies
																) values (
																	$spot_pkey,
																	$dataset_pkey,
																	$project_pkey,
																	$thisuserpkey,
																	'$saverocktype',
																	'$savemetamorphic'
																);
									");

								}

							}

						}

					}

				}//end if strat section

			}//end foreach spot

		}
	}

	public function deletePGDataset($datasetid){
		$datasetid = $this->nodeId($datasetid);

		//delete neo4j dataset from postgres for search

		$thisuserpkey = $this->userpkey;
		$this->db->query("delete from dataset where strabo_dataset_id='$datasetid' and user_pkey=$thisuserpkey");

	}

	public function deletePGProject($projectid){
		$projectid = $this->nodeId($projectid);

		//add neo4j dataset to postgres for search

		$thisuserpkey = $this->userpkey;

		$this->db->query("delete from project where strabo_project_id='$projectid' and user_pkey=$thisuserpkey");

	}

	public function getKeywords($var){

		if(is_object($var)){
			foreach($var as $key=>$value){
				if($key!="id" && $key!="date" && $key!="strat_section_id" && $key!="modified_timestamp" && $key!="self" && $key!="time" && $key!="image_type"){
					$out .= " " . $this->getKeywords($value);
				}
			}
		}elseif(is_array($var)){
			if(array_keys($var) !== range(0, count($var) - 1)){
				//associative
				foreach($var as $key=>$value){
					if($key!="id" && $key!="date" && $key!="strat_section_id" && $key!="modified_timestamp" && $key!="self" && $key!="time" && $key!="image_type"){
						$out .= " " . $this->getKeywords($value);
					}
				}
			}else{
				foreach($var as $v){
					$out .= " " . $this->getKeywords($v);
				}
			}

		}else{
			if(!is_numeric($var) && !is_bool($var)){
				$out .= " " . $var;
			}
		}

		return $out;
	}

	/**********************************************************************
	*  StraboTools analyses
	*
	*  StraboTools analyses are fully separate from the StraboField
	*  workflow by design (Jason, 2026-07-07): no :Image nodes, no
	*  dbimages/ storage, no HAS_IMAGE links, invisible to StraboField
	*  endpoints. Analyses are flat per-user records with no graph
	*  relationships, so they live entirely in PostgreSQL: one
	*  strabotools_analyses row per (client record UUID, userpkey).
	*  Files live in /srv/app/www/straboToolsImages/ named by the
	*  strabotools_image_seq sequence. Queryable scalars are individual
	*  columns; the full client payload (including arrays like
	*  attitudeRowMajor) is kept losslessly in the analysis jsonb column.
	*/

	private function toolsUuidValid($id){
		if(!is_string($id)){ return false; }
		return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $id) === 1;
	}

	public function insertToolsAnalysis($post,$file){

		$data = array();

		$imagefilename = $file['name'];
		$imagefiletmp_name = $file['tmp_name'];

		$error="";

		if($imagefiletmp_name==""){
			$error.="No image file provided. ";
		}

		$analysisraw = isset($post['analysis']) ? $post['analysis'] : "";
		$analysis = json_decode($analysisraw, true);

		if(!is_array($analysis)){
			$error.="Field 'analysis' must be a JSON object. ";
		}

		$id = (is_array($analysis) && isset($analysis['id'])) ? $analysis['id'] : "";
		if(!$this->toolsUuidValid($id)){
			$error.="analysis.id must be a UUID. ";
		}

		if($error!=""){
			$data["Error"] = $error;
			return $data;
		}

		$imagesha1 = sha1_file($imagefiletmp_name);
		$modified_timestamp = (int)round(microtime(true)*1000);

		//searchable scalar projections out of the analysis payload
		//(absent/invalid values stay null -> SQL NULL via pg_execute)
		$scalars = array(
			'spot_name' => null, 'notes' => null, 'capture_date' => null,
			'saved_date' => null, 'app_version' => null, 'device_model' => null,
			'schema_version' => null, 'azimuth_offset_degrees' => null, 'attitude_gap_seconds' => null,
			'latitude' => null, 'longitude' => null, 'horizontal_error_meters' => null,
			'vertical_error_meters' => null, 'elevation_meters' => null,
			'fabric_azimuth_degrees' => null, 'fabric_rake_degrees' => null,
			'axial_ratio' => null, 'trend_degrees' => null, 'plunge_degrees' => null,
			'color_index_percent' => null, 'mode_phase_count' => null,
			'color_index_adaptive' => null,
		);

		foreach(array('spotName'=>'spot_name','notes'=>'notes','captureDate'=>'capture_date','savedDate'=>'saved_date','appVersion'=>'app_version','deviceModel'=>'device_model') as $key=>$col){
			if(isset($analysis[$key]) && is_string($analysis[$key]) && $analysis[$key]!==""){
				$scalars[$col] = $analysis[$key];
			}
		}

		foreach(array('schemaVersion'=>'schema_version','azimuthOffsetDegrees'=>'azimuth_offset_degrees','attitudeGapSeconds'=>'attitude_gap_seconds') as $key=>$col){
			if(isset($analysis[$key]) && is_numeric($analysis[$key])){
				$scalars[$col] = $analysis[$key]+0;
			}
		}

		if(isset($analysis['position']) && is_array($analysis['position'])){
			foreach(array('latitude'=>'latitude','longitude'=>'longitude','horizontalErrorMeters'=>'horizontal_error_meters','verticalErrorMeters'=>'vertical_error_meters','elevationMeters'=>'elevation_meters') as $key=>$col){
				if(isset($analysis['position'][$key]) && is_numeric($analysis['position'][$key])){
					$scalars[$col] = $analysis['position'][$key]+0;
				}
			}
		}

		if(isset($analysis['measurements']) && is_array($analysis['measurements'])){
			foreach(array('fabricAzimuthDegrees'=>'fabric_azimuth_degrees','fabricRakeDegrees'=>'fabric_rake_degrees','axialRatio'=>'axial_ratio','trendDegrees'=>'trend_degrees','plungeDegrees'=>'plunge_degrees','colorIndexPercent'=>'color_index_percent','modePhaseCount'=>'mode_phase_count') as $key=>$col){
				if(isset($analysis['measurements'][$key]) && is_numeric($analysis['measurements'][$key])){
					$scalars[$col] = $analysis['measurements'][$key]+0;
				}
			}
			if(isset($analysis['measurements']['colorIndexAdaptive']) && is_bool($analysis['measurements']['colorIndexAdaptive'])){
				//pg_execute would send PHP false as '', so pass PG boolean literals
				$scalars['color_index_adaptive'] = $analysis['measurements']['colorIndexAdaptive'] ? 't' : 'f';
			}
		}

		//full lossless payload (arrays like attitudeRowMajor/modePercentages live here)
		$analysisjson = json_encode($analysis, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		//********************************************************************
		// check to see if analysis already exists (idempotent by client UUID)
		//********************************************************************
		$existing = $this->db->get_row_prepared("SELECT filename, created_timestamp FROM strabotools_analyses WHERE id = $1 AND userpkey = $2", array($id, (int)$this->userpkey));

		if($existing !== null){
			//analysis exists: update in place, keep filename + created_timestamp
			$filename = $existing->filename;
			$created_timestamp = (int)$existing->created_timestamp;
		}else{
			//new analysis
			$filename = (string)$this->db->get_var("SELECT nextval('strabotools_image_seq');");
			$created_timestamp = $modified_timestamp;
		}

		//single upsert; ON CONFLICT keeps the stored filename/created_timestamp/created_by
		//even if a concurrent upload of the same UUID slipped in after the SELECT above
		$this->db->prepare_query("
			INSERT INTO strabotools_analyses (
				id, userpkey, created_by, filename, origfilename, imagesha1,
				created_timestamp, modified_timestamp,
				spot_name, notes, capture_date, saved_date, app_version, device_model,
				schema_version, azimuth_offset_degrees, attitude_gap_seconds,
				latitude, longitude, horizontal_error_meters, vertical_error_meters, elevation_meters,
				fabric_azimuth_degrees, fabric_rake_degrees, axial_ratio, trend_degrees,
				plunge_degrees, color_index_percent, mode_phase_count, color_index_adaptive,
				analysis
			) VALUES (
				$1, $2, $3, $4, $5, $6, $7, $8,
				$9, $10, $11, $12, $13, $14,
				$15, $16, $17,
				$18, $19, $20, $21, $22,
				$23, $24, $25, $26,
				$27, $28, $29, $30,
				$31::jsonb
			)
			ON CONFLICT (id, userpkey) DO UPDATE SET
				origfilename = EXCLUDED.origfilename,
				imagesha1 = EXCLUDED.imagesha1,
				modified_timestamp = EXCLUDED.modified_timestamp,
				spot_name = EXCLUDED.spot_name,
				notes = EXCLUDED.notes,
				capture_date = EXCLUDED.capture_date,
				saved_date = EXCLUDED.saved_date,
				app_version = EXCLUDED.app_version,
				device_model = EXCLUDED.device_model,
				schema_version = EXCLUDED.schema_version,
				azimuth_offset_degrees = EXCLUDED.azimuth_offset_degrees,
				attitude_gap_seconds = EXCLUDED.attitude_gap_seconds,
				latitude = EXCLUDED.latitude,
				longitude = EXCLUDED.longitude,
				horizontal_error_meters = EXCLUDED.horizontal_error_meters,
				vertical_error_meters = EXCLUDED.vertical_error_meters,
				elevation_meters = EXCLUDED.elevation_meters,
				fabric_azimuth_degrees = EXCLUDED.fabric_azimuth_degrees,
				fabric_rake_degrees = EXCLUDED.fabric_rake_degrees,
				axial_ratio = EXCLUDED.axial_ratio,
				trend_degrees = EXCLUDED.trend_degrees,
				plunge_degrees = EXCLUDED.plunge_degrees,
				color_index_percent = EXCLUDED.color_index_percent,
				mode_phase_count = EXCLUDED.mode_phase_count,
				color_index_adaptive = EXCLUDED.color_index_adaptive,
				analysis = EXCLUDED.analysis
		", array(
			$id, (int)$this->userpkey, (int)$this->userpkey, $filename, (string)$imagefilename, (string)$imagesha1,
			$created_timestamp, $modified_timestamp,
			$scalars['spot_name'], $scalars['notes'], $scalars['capture_date'], $scalars['saved_date'], $scalars['app_version'], $scalars['device_model'],
			$scalars['schema_version'], $scalars['azimuth_offset_degrees'], $scalars['attitude_gap_seconds'],
			$scalars['latitude'], $scalars['longitude'], $scalars['horizontal_error_meters'], $scalars['vertical_error_meters'], $scalars['elevation_meters'],
			$scalars['fabric_azimuth_degrees'], $scalars['fabric_rake_degrees'], $scalars['axial_ratio'], $scalars['trend_degrees'],
			$scalars['plunge_degrees'], $scalars['color_index_percent'], $scalars['mode_phase_count'], $scalars['color_index_adaptive'],
			$analysisjson
		));

		copy ( $imagefiletmp_name , "/srv/app/www/straboToolsImages/$filename" );

		$data['self']="https://strabospot.org/db/strabotools/$id";
		$data['id']=$id;
		$data['filename']=$filename;

		return $data;

	}

	public function getToolsAnalysisInfo($analysis_id){

		$data = new stdClass();
		$data->count = 0;

		if(!$this->toolsUuidValid($analysis_id)){
			return $data;
		}

		$row = $this->db->get_row_prepared("SELECT filename, origfilename, created_timestamp, modified_timestamp, analysis FROM strabotools_analyses WHERE id = $1 AND userpkey = $2", array($analysis_id, (int)$this->userpkey));

		if($row === null){
			return $data;
		}

		$data->count = 1;
		$data->id = $analysis_id;
		$data->filename = $row->filename;
		$data->origfilename = $row->origfilename !== null ? $row->origfilename : "";
		$extension = $data->origfilename != "" ? strtolower(pathinfo($data->origfilename, PATHINFO_EXTENSION)) : "";
		if($extension=="" || $extension=="jpg"){ $extension = "jpeg"; }
		$data->extension = $extension;
		//bigints come back from PG as strings; the API contract serves numbers
		$data->modified_timestamp = (int)$row->modified_timestamp;
		$data->created_timestamp = (int)$row->created_timestamp;
		$data->analysis = json_decode($row->analysis);

		return $data;

	}

	public function getMyToolsAnalyses(){

		$data['analyses'] = array();

		$rows = $this->db->get_results_prepared("SELECT id, filename, created_timestamp, modified_timestamp, analysis FROM strabotools_analyses WHERE userpkey = $1 ORDER BY modified_timestamp DESC", array((int)$this->userpkey));

		foreach((array)$rows as $row){

			$entry = array();
			$entry['id'] = $row->id;
			$entry['self'] = "https://strabospot.org/db/strabotools/".$entry['id'];
			$entry['filename'] = $row->filename;
			$entry['modified_timestamp'] = (int)$row->modified_timestamp;
			$entry['created_timestamp'] = (int)$row->created_timestamp;
			$entry['analysis'] = json_decode($row->analysis);

			$data['analyses'][] = $entry;

		}

		return $data;

	}

	public function deleteToolsAnalysis($analysis_id){

		if(!$this->toolsUuidValid($analysis_id)){
			return false;
		}

		$row = $this->db->get_row_prepared("SELECT filename FROM strabotools_analyses WHERE id = $1 AND userpkey = $2", array($analysis_id, (int)$this->userpkey));

		if($row === null){
			return false;
		}

		$filename = $row->filename !== null ? $row->filename : "";

		$this->db->prepare_query("DELETE FROM strabotools_analyses WHERE id = $1 AND userpkey = $2", array($analysis_id, (int)$this->userpkey));

		if($filename!="" && file_exists("/srv/app/www/straboToolsImages/$filename")){
			unlink("/srv/app/www/straboToolsImages/$filename");
		}

		return true;

	}

}