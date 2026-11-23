<?php
/*
	Question2Answer Tagging Tools plugin
	Copyright (C) 2011 Scott Vivian
	License: https://www.gnu.org/licenses/gpl.html
 */

require_once QA_INCLUDE_DIR . 'app/posts.php';
require_once QA_INCLUDE_DIR . 'util/string.php';
require_once 'qa-tt-helper.php';

class qa_tagging_tools_ajax
{
	private $process_tags = 5;

	public function match_request($request)
	{
		return $request == 'ajax-tagging-tools';
	}

	public function process_request($request)
	{
		if (qa_post_text('action') === 'rename-tag') {
			$this->process_tag_rename();
			return;
		}

		$userlevel = qa_get_logged_in_level();
		if ($userlevel < QA_USER_LEVEL_SUPER)
			return;

		$synonyms = qa_tt_helper::synonyms_to_array(qa_tt_helper::get_tag_synonyms());                      //qa_opt('tagging_tools_synonyms'));
		
		$cycles = $this -> detectCycles($synonyms);
		if($cycles) {
	#		return array ( "error" => "Cyclic dependency");
		}

		$from = [];
		foreach ($synonyms as $syn) {
			$from[] = "'" . qa_db_escape_string($syn['from']) . "'";
		}

		if (empty($from)) {
			echo '0';
			return;
		}

		// basic select
		$sql_suffix = 'FROM ^posts p, ^posttags t, ^words w WHERE w.wordid=t.wordid AND p.postid=t.postid AND BINARY w.word IN (' . implode(',', $from) . ')';

		// get total
		$sql_count = "SELECT count(*) AS total $sql_suffix";
		$result = qa_db_query_sub($sql_count);
		$count = qa_db_read_one_assoc($result, true);

		if ($count['total'] == 0) {
			$this->rename_exam_tags($synonyms);
			echo '0';
			return;
		}
		else {
			$this->rename_exam_tags($synonyms);
		}

		// get some posts to edit
		$sql = "SELECT p.postid, BINARY p.tags AS tags $sql_suffix LIMIT {$this->process_tags}";
		$result = qa_db_query_sub($sql);
		$questions = qa_db_read_all_assoc($result);

		qa_suspend_event_reports(true); // avoid infinite loop
		$userid = qa_get_logged_in_userid();
		foreach ($questions as $q) {
			$oldtags = qa_tagstring_to_tags(@$q['tags']);
			$newtags = qa_tt_helper::convert_tags($oldtags, $synonyms);

			// Normalize both arrays for reliable comparison
			$old_normalized = array_unique(array_map('trim', $oldtags));
			$new_normalized = array_unique(array_map('trim', $newtags));

			sort($old_normalized);
			sort($new_normalized);

			if ($old_normalized !== $new_normalized) {
				$this->qa_post_set_content($q['postid'], null, null, null, $newtags, null, null, $userid);
				//qa_post_set_content($q['postid'], null, null, null, $newtags, null, null, $userid);
			}
			//$this->qa_post_set_content($q['postid'], null, null, null, $newtags, null, null, $userid);
		}
		qa_suspend_event_reports(false);


		echo $count['total'];
	}

	private function process_tag_rename()
	{
		header('Content-Type: application/json; charset=utf-8');
		if (!qa_tt_helper::can_manage_tag_tools()) {
			header('HTTP/1.1 403 Forbidden');
			echo json_encode(['error' => 'You do not have permission to rename tags.']);
			return;
		}
		if (!qa_check_form_security_code('tagging-tools-rename', qa_post_text('code'))) {
			header('HTTP/1.1 400 Bad Request');
			echo json_encode(['error' => 'The form expired. Reload the tag edit page.']);
			return;
		}

		$oldTag = strtolower(trim(qa_post_text('rename_from')));
		$newTag = strtolower(trim(qa_post_text('rename_to')));
		if (!preg_match('/^[a-z0-9][a-z0-9&_-]{0,79}$/', $oldTag)
			|| !preg_match('/^[a-z0-9][a-z0-9&_-]{0,79}$/', $newTag)
			|| $oldTag === $newTag) {
			header('HTTP/1.1 400 Bad Request');
			echo json_encode(['error' => 'Enter a different valid lowercase tag name.']);
			return;
		}

		qa_tt_helper::ensure_hierarchy_table();
		$oldWord = qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT wordid, word FROM ^words WHERE word = $ AND tagcount > 0 LIMIT 1',
			$oldTag
		), true);
		if (!$oldWord) {
			echo json_encode(['error' => 'The source tag is no longer active.']);
			return;
		}
		$newWordId = qa_db_read_one_value(qa_db_query_sub(
			'SELECT wordid FROM ^words WHERE word = $ AND tagcount > 0 LIMIT 1',
			$newTag
		), true);
		if ($newWordId && $this->rename_would_create_cycle((int)$oldWord['wordid'], (int)$newWordId)) {
			header('HTTP/1.1 400 Bad Request');
			echo json_encode(['error' => 'That rename would create a cycle in the tag hierarchy.']);
			return;
		}

		qa_tt_helper::ensure_hierarchy_table();
		qa_db_query_sub(
			'INSERT INTO ^tag_synonyms (synonym, tag) VALUES ($, $) ON DUPLICATE KEY UPDATE tag = VALUES(tag)',
			$oldTag,
			$newTag
		);

		$questions = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT DISTINCT p.postid, p.tags FROM ^posts p '
			. 'JOIN ^posttags pt ON pt.postid = p.postid '
			. 'JOIN ^words w ON w.wordid = pt.wordid '
			. 'WHERE p.type = "Q" AND w.wordid = # ORDER BY p.postid LIMIT #',
			(int)$oldWord['wordid'],
			$this->process_tags
		));

		qa_suspend_event_reports(true);
		try {
			$userid = qa_get_logged_in_userid();
			foreach ($questions as $question) {
				$oldTags = qa_tagstring_to_tags($question['tags'] ?? '');
				$newTags = qa_tt_helper::convert_tags($oldTags, [['from' => $oldTag, 'to' => $newTag]]);
				$this->qa_post_set_content((int)$question['postid'], null, null, null, $newTags, null, null, $userid);
			}
		} finally {
			qa_suspend_event_reports(false);
		}

		$remaining = (int)qa_db_read_one_value(qa_db_query_sub(
			'SELECT COUNT(DISTINCT p.postid) FROM ^posts p '
			. 'JOIN ^posttags pt ON pt.postid = p.postid '
			. 'JOIN ^words w ON w.wordid = pt.wordid '
			. 'WHERE p.type = "Q" AND w.wordid = #',
			(int)$oldWord['wordid']
		), true);
		if ($remaining === 0) {
			$this->rename_exam_tags([['from' => $oldTag, 'to' => $newTag]]);
			$this->finish_tag_rename((int)$oldWord['wordid'], $newTag);
		}

		echo json_encode([
			'old_tag' => $oldTag,
			'new_tag' => $newTag,
			'updated' => count($questions),
			'remaining' => $remaining,
			'done' => $remaining === 0,
		]);
	}

	private function finish_tag_rename($oldWordId, $newTag)
	{
		qa_db_query_sub('INSERT IGNORE INTO ^words (word, tagcount) VALUES ($, 0)', $newTag);
		$newWordId = (int)qa_db_read_one_value(qa_db_query_sub(
			'SELECT wordid FROM ^words WHERE word = $ LIMIT 1',
			$newTag
		), true);
		if (!$newWordId || $newWordId === $oldWordId) {
			return;
		}
		$oldTag = qa_db_read_one_value(qa_db_query_sub(
			'SELECT word FROM ^words WHERE wordid = #',
			$oldWordId
		), true);
		if ($oldTag) {
			qa_db_query_sub('UPDATE ^categories SET tags = $ WHERE tags = $', $newTag, $oldTag);
		}

		qa_db_query_sub(
			'INSERT IGNORE INTO ^tag_hierarchy (parent_wordid, child_wordid) '
			. 'SELECT parent_wordid, # FROM ^tag_hierarchy WHERE child_wordid = #',
			$newWordId,
			$oldWordId
		);
		qa_db_query_sub(
			'INSERT IGNORE INTO ^tag_hierarchy (parent_wordid, child_wordid) '
			. 'SELECT #, child_wordid FROM ^tag_hierarchy WHERE parent_wordid = #',
			$newWordId,
			$oldWordId
		);
		qa_db_query_sub('DELETE FROM ^tag_hierarchy WHERE parent_wordid = # OR child_wordid = #', $oldWordId, $oldWordId);
		qa_db_query_sub(
			'INSERT IGNORE INTO ^tag_types (wordid, tag_type, source) '
			. 'SELECT #, tag_type, source FROM ^tag_types WHERE wordid = #',
			$newWordId,
			$oldWordId
		);
		qa_db_query_sub(
			'INSERT IGNORE INTO ^tag_descriptions (wordid, description, source) '
			. 'SELECT #, description, source FROM ^tag_descriptions WHERE wordid = #',
			$newWordId,
			$oldWordId
		);
		qa_db_query_sub('DELETE FROM ^tag_types WHERE wordid = #', $oldWordId);
		qa_db_query_sub('DELETE FROM ^tag_descriptions WHERE wordid = #', $oldWordId);
	}

	private function rename_would_create_cycle($oldWordId, $newWordId)
	{
		$rows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT parent_wordid, child_wordid FROM ^tag_hierarchy'
		));
		$childrenByParent = [];
		$indegree = [];
		foreach ($rows as $row) {
			$parentId = (int)$row['parent_wordid'] === $oldWordId ? $newWordId : (int)$row['parent_wordid'];
			$childId = (int)$row['child_wordid'] === $oldWordId ? $newWordId : (int)$row['child_wordid'];
			if ($parentId === $childId) {
				return true;
			}
			if (isset($childrenByParent[$parentId]) && in_array($childId, $childrenByParent[$parentId], true)) {
				continue;
			}
			$childrenByParent[$parentId][] = $childId;
			$indegree[$childId] = ($indegree[$childId] ?? 0) + 1;
			$indegree[$parentId] = $indegree[$parentId] ?? 0;
		}

		$pending = [];
		foreach ($indegree as $wordId => $degree) {
			if ($degree === 0) {
				$pending[] = $wordId;
			}
		}
		$processed = 0;
		while ($pending) {
			$parentId = array_pop($pending);
			$processed++;
			foreach ($childrenByParent[$parentId] ?? [] as $childId) {
				$indegree[$childId]--;
				if ($indegree[$childId] === 0) {
					$pending[] = $childId;
				}
			}
		}
		return $processed !== count($indegree);
	}

	function detectCycles(array $synonyms)
	{
		// Build adjacency list
		$graph = [];
		foreach ($synonyms as $pair) {
			$a = $pair['from'];
			$b = $pair['to'];
			
			if ($b === "") continue; // ignore empty target

			$graph[$a][] = $b;
			if (!isset($graph[$b])) $graph[$b] = []; // ensure node exists
		}

		$visited = [];
		$stack   = [];
		$cycles  = [];

		// DFS helper
		$dfs = function($node, $path) use (&$dfs, &$graph, &$visited, &$stack, &$cycles) {
			$visited[$node] = true;
			$stack[$node] = true;
			$path[] = $node;

			foreach ($graph[$node] as $neighbor) {

				if (!isset($visited[$neighbor])) {
					// continue DFS
					$dfs($neighbor, $path);

				} elseif (!empty($stack[$neighbor])) {
					// cycle found → extract cycle path
					$cycleStart = array_search($neighbor, $path);
					if ($cycleStart !== false) {
						$cycle = array_slice($path, $cycleStart);
						$cycles[] = $cycle;
					}
				}
			}

			unset($stack[$node]);
		};

		// Run DFS from all nodes
		foreach ($graph as $node => $_) {
			if (!isset($visited[$node])) {
				$dfs($node, []);
			}
		}

		return $cycles;
	}

	private function rename_exam_tags($synonyms) {
		//for exams
		// get some exam posts to edit
		//$sql_e_suffix = 'FROM ^exams e, ^posttags t, ^words w WHERE w.wordid=t.wordid AND e.postid=t.postid AND BINARY w.word IN (' . implode(',', $from) . ')';
		$sql = "SELECT e.postid, e.tag AS tag from ^exams e";
		$result = qa_db_query_sub($sql);
		$exams = qa_db_read_all_assoc($result);
		qa_suspend_event_reports(true); // avoid infinite loop
		$userid = qa_get_logged_in_userid();
		foreach ($exams as $e) {
			$oldtags = qa_tagstring_to_tags(@$e['tag']);
			$newtags_array = qa_tt_helper::convert_tags($oldtags, $synonyms);
			$newtags = qa_tags_to_tagstring($newtags_array);
			if(!trim($newtags)) continue;
			$usql = "update ^exams set tag = $ where postid = #";
			$result = qa_db_query_sub($usql, $newtags, $e['postid']);
			//$this->qa_exam_set_content($e['postid'], null, null, null, $newtags, null, null, $userid);
		}
		qa_suspend_event_reports(false);
	}

	// TEMPORARY duplicate of qa_post_set_content in order to allow saving silently
	private function qa_post_set_content($postid, $title, $content, $format = null, $tags = null, $notify = null, $email = null, $byuserid = null, $extravalue = null, $name = null)
	{
		$oldpost = qa_post_get_full($postid, 'QAC');

		if (!isset($title))
			$title = $oldpost['title'];

		if (!isset($content))
			$content = $oldpost['content'];

		if (!isset($format))
			$format = $oldpost['format'];

		if (!isset($tags))
			$tags = qa_tagstring_to_tags($oldpost['tags']);

		if (isset($notify) || isset($email))
			$setnotify = qa_combine_notify_email($oldpost['userid'], isset($notify) ? $notify : isset($oldpost['notify']),
				isset($email) ? $email : $oldpost['notify']);
		else
			$setnotify = $oldpost['notify'];

		$byhandle = qa_userid_to_handle($byuserid);

		$text = qa_post_content_to_text($content, $format);

		switch ($oldpost['basetype']) {
		case 'Q':
			$tagstring = qa_post_tags_to_tagstring($tags);
			// SV: added parameters to save silently
			qa_question_set_content($oldpost, $title, $content, $format, $text, $tagstring, $setnotify, $byuserid, $byhandle, null, $extravalue, $name, false, true);
			break;

		case 'A':
			$question = qa_post_get_full($oldpost['parentid'], 'Q');
			// SV: added parameters to save silently
			qa_answer_set_content($oldpost, $content, $format, $text, $setnotify, $byuserid, $byhandle, null, $question, $name, false, true);
			break;

		case 'C':
			$parent = qa_post_get_full($oldpost['parentid'], 'QA');
			$question = qa_post_parent_to_question($parent);
			// SV: added parameters to save silently
			qa_comment_set_content($oldpost, $content, $format, $text, $setnotify, $byuserid, $byhandle, null, $question, $parent, $name, false, true);
			break;
		}
	}
}
