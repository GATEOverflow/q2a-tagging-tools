<?php

if (!defined('QA_VERSION')) {
	exit;
}

require_once 'qa-tt-helper.php';

class qa_tt_hierarchy_page
{
	private array $bookTopicMaps = [];
	private array $bookCategoryNoteCache = [];

	public function match_request($request)
	{
		return in_array($request, ['tag-hierarchy', 'tag-quick-search', 'tag-ai-suggest', 'tag-profile-preference'], true);
	}

	public function process_request($request)
	{
		if ($request === 'tag-ai-suggest') {
			$this->suggest_tag_details();
			return;
		}
		if ($request === 'tag-profile-preference') {
			return $this->save_preferred_exam();
		}
		if ($request === 'tag-quick-search') {
			$this->search_tags();
			return;
		}

		qa_tt_helper::ensure_hierarchy_table();
		if (qa_clicked('save_tag_description')) {
			$result = $this->save_tag_description();
			if (empty($result['error'])) {
				qa_redirect('tag-edit/' . $result['tag']);
			}
			return $this->render_page($result['error']);
		}
		if (qa_clicked('save_tag_parents')) {
			if (qa_get_logged_in_level() < QA_USER_LEVEL_ADMIN) {
				header('HTTP/1.1 403 Forbidden');
				return $this->access_denied();
			}

			$result = $this->save_parents();
			if (empty($result['error'])) {
				qa_redirect('tag-edit/' . $result['child_tag']);
			}

			return $this->render_page($result['error']);
		}

		return $this->render_page();
	}

	private function suggest_tag_details()
	{
		header('Content-Type: application/json; charset=utf-8');
		if (!qa_tt_helper::can_manage_tag_tools()) {
			header('HTTP/1.1 403 Forbidden');
			echo json_encode(['error' => 'You do not have permission to use tag tools.']);
			return;
		}
		if (!qa_check_form_security_code('tagging-tools-metadata', qa_post_text('code'))) {
			header('HTTP/1.1 400 Bad Request');
			echo json_encode(['error' => 'The form expired. Reload the tag edit page.']);
			return;
		}
		qa_tt_helper::ensure_hierarchy_table();
		$result = qa_tt_helper::generate_tag_ai_suggestion(trim(qa_post_text('tag')));
		echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	}

	private function save_preferred_exam()
	{
		if (!qa_is_logged_in()) {
			header('HTTP/1.1 403 Forbidden');
			return $this->access_denied();
		}
		if (!qa_check_form_security_code('tag-profile-preference', qa_post_text('code'))) {
			return $this->render_page('The form expired. Reload your profile and try again.');
		}
		$exam = qa_post_text('preferred_exam');
		$options = qa_tt_helper::preferred_exam_options();
		if (!isset($options[$exam])) {
			return $this->render_page('Choose a supported exam book.');
		}
		require_once QA_INCLUDE_DIR . 'db/metas.php';
		qa_db_usermeta_set((int)qa_get_logged_in_userid(), 'tagging_tools_preferred_exam', $exam);
		qa_redirect('user/' . qa_get_logged_in_handle());
	}

	private function save_tag_description()
	{
		if (!qa_tt_helper::can_manage_tag_tools()) {
			return ['error' => 'You do not have permission to edit tag descriptions.'];
		}
		if (!qa_check_form_security_code('tagging-tools-metadata', qa_post_text('code'))) {
			return ['error' => 'The form expired. Reload the tag edit page and try again.'];
		}
		$tag = trim(qa_post_text('tag'));
		$word = $this->active_tag($tag);
		if (!$word) {
			return ['error' => 'This tag is no longer active.'];
		}
		$type = qa_db_read_one_value(qa_db_query_sub(
			'SELECT tag_type FROM ^tag_types WHERE wordid = #',
			(int)$word['wordid']
		), true);
		if ($type !== 'subject') {
			return ['error' => 'Short descriptions are limited to tags classified as subjects.'];
		}
		$description = trim(strip_tags(qa_post_text('description')));
		if (qa_strlen($description) > 250) {
			return ['error' => 'Descriptions must be 250 characters or fewer.'];
		}
		if ($description === '') {
			qa_db_query_sub('DELETE FROM ^tag_descriptions WHERE wordid = #', (int)$word['wordid']);
		} else {
			qa_db_query_sub(
				'REPLACE INTO ^tag_descriptions (wordid, description, source) VALUES (#, $, "manual")',
				(int)$word['wordid'],
				$description
			);
		}
		return ['tag' => $word['word']];
	}

	private function access_denied()
	{
		$content = qa_content_prepare();
		$content['title'] = 'Tag hierarchy';
		$content['error'] = 'Administrator access is required to edit parent tags.';
		return $content;
	}

	private function search_tags()
	{
		qa_tt_helper::ensure_hierarchy_table();
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: public, max-age=60');

		$term = trim((string)qa_get('q'));
		if (qa_strlen($term) < 2) {
			echo '[]';
			return;
		}

		$rows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT w.word, w.tagcount, COALESCE(t.tag_type, "unclassified") AS tag_type '
			. 'FROM ^words w LEFT JOIN ^tag_types t ON t.wordid = w.wordid '
			. 'WHERE w.tagcount > 0 AND LOCATE($, w.word) = 1 '
			. 'ORDER BY w.tagcount DESC, w.word ASC LIMIT 15',
			$term
		));

		$results = [];
		foreach ($rows as $row) {
			$results[] = [
				'word' => $row['word'],
				'count' => (int)$row['tagcount'],
				'type' => $row['tag_type'],
				'url' => qa_path('tag/' . $row['word']),
			];
		}

		echo json_encode($results, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	}

	private function save_parents()
	{
		if (!qa_check_form_security_code('tag-hierarchy', qa_post_text('code'))) {
			return ['error' => 'The form expired. Reload the tag edit page and try again.'];
		}

		$childTag = trim(qa_post_text('child_tag'));
		$child = $this->active_tag($childTag);
		if (!$child) {
			return ['error' => 'The child tag does not exist or is no longer in use.'];
		}
		$tagType = qa_post_text('tag_type');
		if (!in_array($tagType, ['subject', 'auxiliary', 'unclassified'], true)) {
			return ['error' => 'Choose a valid tag classification.'];
		}

		$submittedParents = $_POST['parent_tags'] ?? [];
		if (!is_array($submittedParents)) {
			return ['error' => 'Invalid parent tag selection.'];
		}

		$parents = [];
		foreach (array_unique($submittedParents) as $parentTag) {
			if (!is_scalar($parentTag)) {
				return ['error' => 'Invalid parent tag selection.'];
			}

			$parentTag = trim((string)$parentTag);
			if ($parentTag === '') {
				continue;
			}

			$parent = $this->active_tag($parentTag);
			if (!$parent) {
				return ['error' => 'One of the selected parent tags is no longer in use.'];
			}
			if ((int)$parent['wordid'] === (int)$child['wordid']) {
				return ['error' => 'A tag cannot be its own parent.'];
			}
			$parentType = qa_db_read_one_value(qa_db_query_sub(
				'SELECT tag_type FROM ^tag_types WHERE wordid = #',
				(int)$parent['wordid']
			), true);
			if ($parentType === 'auxiliary') {
				return ['error' => 'Auxiliary tags cannot be used as parents in the topic hierarchy.'];
			}

			$parents[(int)$parent['wordid']] = $parent['word'];
		}
		if ($tagType === 'auxiliary' && $parents) {
			return ['error' => 'Auxiliary tags cannot have parents in the topic hierarchy.'];
		}

		if ($this->would_create_cycle((int)$child['wordid'], array_keys($parents))) {
			return ['error' => 'That selection would create a cycle in the tag hierarchy.'];
		}

		qa_db_query_sub('DELETE FROM ^tag_hierarchy WHERE child_wordid = #', (int)$child['wordid']);
		foreach (array_keys($parents) as $parentWordId) {
			qa_db_query_sub(
				'INSERT INTO ^tag_hierarchy (parent_wordid, child_wordid) VALUES (#, #)',
				$parentWordId,
				(int)$child['wordid']
			);
		}
		qa_db_query_sub(
			'INSERT INTO ^tag_types (wordid, tag_type, source) VALUES (#, $, "admin") '
			. 'ON DUPLICATE KEY UPDATE tag_type = VALUES(tag_type), source = "admin"',
			(int)$child['wordid'],
			$tagType
		);

		return ['child_tag' => $child['word']];
	}

	private function active_tag($tag)
	{
		return qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT wordid, word FROM ^words WHERE word = $ AND tagcount > 0 LIMIT 1',
			$tag
		), true);
	}

	private function would_create_cycle($childWordId, array $newParentWordIds)
	{
		if (!$newParentWordIds) {
			return false;
		}

		$rows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT parent_wordid, child_wordid FROM ^tag_hierarchy'
		));
		$childrenByParent = [];
		foreach ($rows as $row) {
			$childrenByParent[(int)$row['parent_wordid']][] = (int)$row['child_wordid'];
		}

		$reachable = [(int)$childWordId => true];
		$pending = [(int)$childWordId];
		while ($pending) {
			$current = array_pop($pending);
			foreach ($childrenByParent[$current] ?? [] as $descendant) {
				if (!isset($reachable[$descendant])) {
					$reachable[$descendant] = true;
					$pending[] = $descendant;
				}
			}
		}

		foreach ($newParentWordIds as $parentWordId) {
			if (isset($reachable[(int)$parentWordId])) {
				return true;
			}
		}

		return false;
	}

	private function render_page($error = '')
	{
		$content = qa_content_prepare();
		$content['title'] = 'Tag hierarchy';
		$html = '<p class="qa-tt-graph-intro">Arrows point from parent tags to their child tags. '
			. '<a href="' . qa_path_html('tags') . '">Browse all tags</a>.</p>';

		if ($error !== '') {
			$html .= '<div class="qa-error">' . qa_html($error) . '</div>';
		}

		$rows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT h.parent_wordid, h.child_wordid, '
			. 'parent.word AS parent_word, parent.tagcount AS parent_count, '
			. 'child.word AS child_word, child.tagcount AS child_count, '
			. 'COALESCE(parent_type.tag_type, "unclassified") AS parent_type, '
			. 'COALESCE(child_type.tag_type, "unclassified") AS child_type, '
			. 'COALESCE(parent_description.description, "") AS parent_description, '
			. 'COALESCE(child_description.description, "") AS child_description '
			. 'FROM ^tag_hierarchy h '
			. 'JOIN ^words parent ON parent.wordid = h.parent_wordid '
			. 'JOIN ^words child ON child.wordid = h.child_wordid '
			. 'LEFT JOIN ^tag_types parent_type ON parent_type.wordid = parent.wordid '
			. 'LEFT JOIN ^tag_types child_type ON child_type.wordid = child.wordid '
			. 'LEFT JOIN ^tag_descriptions parent_description ON parent_description.wordid = parent.wordid '
			. 'LEFT JOIN ^tag_descriptions child_description ON child_description.wordid = child.wordid '
			. 'WHERE parent.tagcount > 0 AND child.tagcount > 0 '
			. 'AND COALESCE(parent_type.tag_type, "unclassified") <> "auxiliary" '
			. 'AND COALESCE(child_type.tag_type, "unclassified") <> "auxiliary" '
			. 'ORDER BY parent.word, child.word'
		));

		if (!$rows) {
			$html .= '<p class="qa-tt-graph-empty">No parent relationships have been added yet. '
				. 'Admins can add them from a tag\'s edit page.</p>';
		} else {
			$subjects = $this->get_top_level_subjects($rows);
			$selectedSubject = trim((string)qa_get('subject'));
			$view = qa_get('view') === 'graph' ? 'graph' : 'toc';
			if ($selectedSubject === 'all') {
				$selectedSubject = '';
			} elseif (!isset($subjects[$selectedSubject])) {
				$selectedSubject = array_key_first($subjects) ?: '';
			}
			$html .= $this->render_view_switch($view, $selectedSubject);
			$html .= $this->render_subject_filter($subjects, $selectedSubject, $view);
			$preferredExam = qa_tt_helper::get_preferred_exam();
			$html .= $view === 'graph'
				? $this->render_graph($rows, $selectedSubject, $preferredExam)
				: $this->render_topic_toc($rows, $selectedSubject, $preferredExam);
		}
		$html .= $this->render_auxiliary_tags();

		$content['custom'] = $html;
		return $content;
	}

	private function render_auxiliary_tags()
	{
		$rows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT w.word FROM ^tag_types t JOIN ^words w ON w.wordid = t.wordid '
			. 'WHERE t.tag_type = "auxiliary" AND w.tagcount > 0 ORDER BY w.word'
		));
		if (!$rows) {
			return '';
		}

		$html = '<section class="qa-tt-auxiliary-tags"><h2>Auxiliary tags</h2><ul>';
		foreach ($rows as $row) {
			$html .= '<li><a href="' . qa_path_html('tag/' . $row['word']) . '">' . qa_html($row['word']) . '</a></li>';
		}
		return $html . '</ul></section>';
	}

	private function get_top_level_subjects(array $rows)
	{
		$nodes = [];
		$childrenByParent = [];
		$indegree = [];
		foreach ($rows as $row) {
			$parentId = (int)$row['parent_wordid'];
			$childId = (int)$row['child_wordid'];
			$nodes[$parentId] = ['word' => $row['parent_word'], 'type' => $row['parent_type']];
			$nodes[$childId] = ['word' => $row['child_word'], 'type' => $row['child_type']];
			$childrenByParent[$parentId][] = $childId;
			$indegree[$childId] = ($indegree[$childId] ?? 0) + 1;
			$indegree[$parentId] = $indegree[$parentId] ?? 0;
		}

		$subjects = [];
		foreach ($indegree as $wordId => $degree) {
			if ($degree === 0 && !empty($childrenByParent[$wordId]) && ($nodes[$wordId]['type'] ?? '') === 'subject') {
				$subjects[$nodes[$wordId]['word']] = $nodes[$wordId]['word'];
			}
		}
		uksort($subjects, 'strcasecmp');
		return $subjects;
	}

	private function render_view_switch(string $view, string $selectedSubject)
	{
		$params = ['subject' => $selectedSubject !== '' ? $selectedSubject : 'all'];
		$outlineParams = $params;
		$graphParams = $params + ['view' => 'graph'];
		return '<nav class="qa-tt-view-switch" aria-label="Hierarchy view">'
			. '<a class="' . ($view === 'toc' ? 'is-active' : '') . '" href="' . qa_path_html('tag-hierarchy', $outlineParams) . '">Outline</a>'
			. '<a class="' . ($view === 'graph' ? 'is-active' : '') . '" href="' . qa_path_html('tag-hierarchy', $graphParams) . '">Graph</a>'
			. '</nav>';
	}

	private function render_subject_filter(array $subjects, string $selectedSubject, string $view)
	{
		$html = '<form class="qa-tt-graph-filter" method="get" action="' . qa_path_html('tag-hierarchy') . '">'
			. '<label for="qa-tt-graph-subject">Top-level subject</label>'
			. '<input type="hidden" name="view" value="' . qa_html($view) . '">'
			. '<select id="qa-tt-graph-subject" name="subject" onchange="this.form.submit()">';
		foreach ($subjects as $word => $label) {
			$html .= '<option value="' . qa_html($word) . '"' . ($selectedSubject === $word ? ' selected' : '') . '>'
				. qa_html(ucwords(str_replace('-', ' ', $label))) . '</option>';
		}
		$html .= '<option value="all"' . ($selectedSubject === '' ? ' selected' : '') . '>All subjects</option>'
			. '</select>';
		if ($selectedSubject !== '') {
			$html .= '<a class="qa-tt-graph-reset" href="' . qa_path_html('tag-hierarchy', ['subject' => 'all']) . '">Show all</a>';
		}
		return $html . '</form>';
	}

	private function get_book_topic_map($exam)
	{
		if (isset($this->bookTopicMaps[$exam])) {
			return $this->bookTopicMaps[$exam];
		}
		$this->bookTopicMaps[$exam] = [];
		$options = qa_tt_helper::preferred_exam_options();
		if (!isset($options[$exam]) || !function_exists('qa_book_get')) {
			return $this->bookTopicMaps[$exam];
		}

		$allowed = array_filter(array_map('trim', explode("\n", (string)qa_book_get('book_viewer_allowed_books'))));
		$allowed = array_fill_keys(array_map('basename', $allowed), true);
		$bookDirectory = qa_book_get('book_plugin_loc');
		if (!$bookDirectory) {
			$bookDirectory = QA_PLUGIN_DIR . 'q2a-book/book';
		} elseif ($bookDirectory[0] !== '/') {
			$bookDirectory = QA_BASE_DIR . ltrim($bookDirectory, '/');
		}
		$siteSlug = strtolower(str_replace(' ', '_', qa_opt('site_title')));
		$baseDirectory = rtrim($bookDirectory, '/') . '/' . $siteSlug . '/';

		foreach ($options[$exam]['books'] as $bookSlug) {
			$relativePath = $bookSlug . '.html';
			if (!isset($allowed[basename($relativePath)])) {
				continue;
			}
			$filePath = $baseDirectory . $relativePath;
			$handle = @fopen($filePath, 'r');
			if (!$handle) {
				continue;
			}
			while (($line = fgets($handle)) !== false) {
				if (strpos($line, 'class="topic-block"') === false
					|| !preg_match_all('/class="topic-block" id="([^"]+)"/', $line, $matches)) {
					continue;
				}
				foreach ($matches[1] as $sectionId) {
					$parts = explode('_topic_', $sectionId, 2);
					if (count($parts) === 2 && $this->has_book_category_notes($bookSlug, (int)$parts[0])
						&& !isset($this->bookTopicMaps[$exam][$parts[1]])) {
						$this->bookTopicMaps[$exam][$parts[1]] = [
							'book' => $bookSlug,
							'section' => 'cat' . (int)$parts[0],
						];
					}
				}
			}
			fclose($handle);
		}
		return $this->bookTopicMaps[$exam];
	}

	private function has_book_category_notes($bookSlug, $categoryId)
	{
		$cacheKey = $bookSlug . ':' . $categoryId;
		if (array_key_exists($cacheKey, $this->bookCategoryNoteCache)) {
			return $this->bookCategoryNoteCache[$cacheKey];
		}
		$category = qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT child.title, parent.title AS parent_title FROM ^categories child '
			. 'LEFT JOIN ^categories parent ON parent.categoryid = child.parentid '
			. 'WHERE child.categoryid = #',
			$categoryId
		), true);
		if (!$category) {
			return $this->bookCategoryNoteCache[$cacheKey] = false;
		}

		$categoryName = !empty($category['parent_title'])
			? $category['parent_title'] . ': ' . $category['title']
			: $category['title'];
		$noteCount = (int)qa_db_read_one_value(qa_db_query_sub(
			'SELECT COUNT(*) FROM ^book_category_intros WHERE bookname = $ AND category = $',
			$bookSlug . '.html',
			$categoryName
		), true);
		return $this->bookCategoryNoteCache[$cacheKey] = $noteCount > 0;
	}

	private function get_book_topic_url($tag, $exam)
	{
		$topic = $this->get_book_topic_map($exam)[$tag] ?? null;
		if (!$topic) {
			return '';
		}
		return qa_path_html('book/' . $topic['book'], ['section' => $topic['section']]);
	}

	private function render_topic_toc(array $rows, string $selectedSubject, string $preferredExam)
	{
		$nodes = [];
		$childrenByParent = [];
		$indegree = [];
		foreach ($rows as $row) {
			$parentId = (int)$row['parent_wordid'];
			$childId = (int)$row['child_wordid'];
			$nodes[$parentId] = [
				'word' => $row['parent_word'],
				'count' => (int)$row['parent_count'],
				'type' => $row['parent_type'],
				'description' => $row['parent_description'],
			];
			$nodes[$childId] = [
				'word' => $row['child_word'],
				'count' => (int)$row['child_count'],
				'type' => $row['child_type'],
				'description' => $row['child_description'],
			];
			$childrenByParent[$parentId][] = $childId;
			$indegree[$childId] = ($indegree[$childId] ?? 0) + 1;
			$indegree[$parentId] = $indegree[$parentId] ?? 0;
		}

		$rootIds = [];
		foreach ($indegree as $wordId => $degree) {
			if ($degree === 0 && !empty($childrenByParent[$wordId])) {
				$rootIds[$nodes[$wordId]['word']] = (int)$wordId;
			}
		}
		if ($selectedSubject !== '') {
			if (!isset($rootIds[$selectedSubject])) {
				return '<p class="qa-tt-graph-empty">No subject outline is available.</p>';
			}
			$rootIds = [$selectedSubject => $rootIds[$selectedSubject]];
		} else {
			foreach ($rootIds as $word => $wordId) {
				if (($nodes[$wordId]['type'] ?? '') !== 'subject') {
					unset($rootIds[$word]);
				}
			}
		}
		uksort($rootIds, 'strcasecmp');

		$html = '<nav class="qa-tt-topic-toc" aria-label="Nested subject topics"><ul class="qa-tt-topic-tree">';
		foreach ($rootIds as $wordId) {
			$html .= $this->render_topic_toc_node($wordId, $nodes, $childrenByParent, [], $preferredExam);
		}
		return $html . '</ul></nav>';
	}

	private function render_topic_toc_node($wordId, array $nodes, array $childrenByParent, array $path, string $preferredExam)
	{
		if (isset($path[$wordId])) {
			return '<li class="qa-tt-topic-cycle">Cycle detected.</li>';
		}
		$node = $nodes[$wordId];
		$path[$wordId] = true;
		$word = (string)$node['word'];
		$bookUrl = $this->get_book_topic_url($word, $preferredExam);
		$description = trim((string)$node['description']);
		$html = '<li class="qa-tt-topic-node">'
			. '<div class="qa-tt-topic-row">'
			. '<a class="qa-tt-topic-tag" href="' . qa_path_html('tag/' . $word) . '"'
			. ($description !== '' ? ' title="' . qa_html($description) . '"' : '')
			. '>' . qa_html($word) . '</a>'
			. '<span class="qa-tt-topic-count">' . (int)$node['count'] . '</span>';
		if ($bookUrl !== '') {
			$html .= '<a class="qa-tt-topic-notes" href="' . $bookUrl . '">Book notes</a>';
		}
		if ($description !== '') {
			$html .= '<span class="qa-tt-topic-description">' . qa_html($description) . '</span>';
		}
		$html .= '</div>';
		$children = $childrenByParent[$wordId] ?? [];
		if ($children) {
			usort($children, function ($left, $right) use ($nodes) {
				return strcasecmp($nodes[$left]['word'], $nodes[$right]['word']);
			});
			$html .= '<ul class="qa-tt-topic-tree">';
			foreach ($children as $childId) {
				$html .= $this->render_topic_toc_node($childId, $nodes, $childrenByParent, $path, $preferredExam);
			}
			$html .= '</ul>';
		}
		return $html . '</li>';
	}

	private function render_graph(array $rows, string $selectedSubject = '', string $preferredExam = 'gate')
	{
		$nodes = [];
		$edges = [];
		$childrenByParent = [];
		$indegree = [];

		foreach ($rows as $row) {
			$parentId = (int)$row['parent_wordid'];
			$childId = (int)$row['child_wordid'];
			$nodes[$parentId] = [
				'word' => $row['parent_word'],
				'count' => (int)$row['parent_count'],
				'type' => $row['parent_type'],
				'description' => $row['parent_description'],
			];
			$nodes[$childId] = [
				'word' => $row['child_word'],
				'count' => (int)$row['child_count'],
				'type' => $row['child_type'],
				'description' => $row['child_description'],
			];
			$edges[] = ['parent' => $parentId, 'child' => $childId];
			$childrenByParent[$parentId][] = $childId;
			$indegree[$childId] = ($indegree[$childId] ?? 0) + 1;
			$indegree[$parentId] = $indegree[$parentId] ?? 0;
		}

		$rootIds = [];
		foreach ($indegree as $wordId => $degree) {
			if ($degree === 0 && !empty($childrenByParent[$wordId])) {
				$rootIds[$nodes[$wordId]['word']] = $wordId;
			}
		}

		$levels = array_fill_keys(array_keys($nodes), 0);
		$pending = [];
		foreach ($indegree as $wordId => $degree) {
			if ($degree === 0) {
				$pending[] = $wordId;
			}
		}

		$processed = 0;
		while ($pending) {
			$parentId = array_shift($pending);
			$processed++;
			foreach ($childrenByParent[$parentId] ?? [] as $childId) {
				$levels[$childId] = max($levels[$childId], $levels[$parentId] + 1);
				$indegree[$childId]--;
				if ($indegree[$childId] === 0) {
					$pending[] = $childId;
				}
			}
		}

		if ($processed !== count($nodes)) {
			return '<p class="qa-tt-graph-empty">The hierarchy contains a cycle and cannot be displayed. '
				. 'Remove the cycle from the affected tags.</p>';
		}

		if ($selectedSubject !== '' && isset($rootIds[$selectedSubject])) {
			$rootId = $rootIds[$selectedSubject];
			$included = [$rootId => true];
			$pending = [$rootId];
			while ($pending) {
				$parentId = array_pop($pending);
				foreach ($childrenByParent[$parentId] ?? [] as $childId) {
					if (!isset($included[$childId])) {
						$included[$childId] = true;
						$pending[] = $childId;
					}
				}
			}

			$nodes = array_intersect_key($nodes, $included);
			$edges = array_values(array_filter($edges, function ($edge) use ($included) {
				return isset($included[$edge['parent']], $included[$edge['child']]);
			}));
			$childrenByParent = [];
			$indegree = array_fill_keys(array_keys($nodes), 0);
			foreach ($edges as $edge) {
				$childrenByParent[$edge['parent']][] = $edge['child'];
				$indegree[$edge['child']]++;
			}
			$levels = array_fill_keys(array_keys($nodes), 0);
			$pending = [];
			foreach ($indegree as $wordId => $degree) {
				if ($degree === 0) {
					$pending[] = $wordId;
				}
			}
			while ($pending) {
				$parentId = array_shift($pending);
				foreach ($childrenByParent[$parentId] ?? [] as $childId) {
					$levels[$childId] = max($levels[$childId], $levels[$parentId] + 1);
					$indegree[$childId]--;
					if ($indegree[$childId] === 0) {
						$pending[] = $childId;
					}
				}
			}
		}

		$groups = [];
		foreach ($nodes as $wordId => $node) {
			$groups[$levels[$wordId]][$wordId] = $node;
		}
		ksort($groups);
		$maxGroupSize = 1;
		foreach ($groups as &$group) {
			uasort($group, function ($left, $right) {
				return strcmp($left['word'], $right['word']);
			});
			$maxGroupSize = max($maxGroupSize, count($group));
		}
		unset($group);

		$nodeWidth = 180;
		$nodeHeight = 92;
		$gapX = 44;
		$gapY = 82;
		$top = 34;
		$marginX = 32;
		$svgWidth = max(860, $marginX * 2 + $maxGroupSize * $nodeWidth + ($maxGroupSize - 1) * $gapX);
		$svgHeight = $top * 2 + count($groups) * ($nodeHeight + $gapY) - $gapY;
		$positions = [];

		foreach ($groups as $level => $group) {
			$groupWidth = count($group) * $nodeWidth + (count($group) - 1) * $gapX;
			$startX = (int)(($svgWidth - $groupWidth) / 2);
			$index = 0;
			foreach ($group as $wordId => $node) {
				$positions[$wordId] = [
					'x' => $startX + $index * ($nodeWidth + $gapX),
					'y' => $top + $level * ($nodeHeight + $gapY),
				];
				$index++;
			}
		}

		$svg = '<div class="qa-tt-graph-wrap"><svg class="qa-tt-graph" role="img" aria-label="Tag parent and child relationships" '
			. 'viewBox="0 0 ' . $svgWidth . ' ' . $svgHeight . '" width="' . $svgWidth . '" height="' . $svgHeight . '">'
			. '<defs><marker id="qa-tt-arrow" markerWidth="10" markerHeight="10" refX="8" refY="3" orient="auto">'
			. '<path d="M0,0 L0,6 L9,3 z" fill="#667085"></path></marker></defs>';

		foreach ($edges as $edge) {
			$parent = $positions[$edge['parent']];
			$child = $positions[$edge['child']];
			$startX = $parent['x'] + (int)($nodeWidth / 2);
			$startY = $parent['y'] + $nodeHeight;
			$endX = $child['x'] + (int)($nodeWidth / 2);
			$endY = $child['y'];
			$curveY = (int)(($startY + $endY) / 2);
			$svg .= '<path class="qa-tt-graph-edge" d="M ' . $startX . ' ' . $startY
				. ' C ' . $startX . ' ' . $curveY . ', ' . $endX . ' ' . $curveY . ', ' . $endX . ' ' . $endY
				. '" marker-end="url(#qa-tt-arrow)"></path>';
		}

		foreach ($nodes as $wordId => $node) {
			$position = $positions[$wordId];
			$word = (string)$node['word'];
			$nodeType = in_array($node['type'], ['subject', 'auxiliary'], true) ? $node['type'] : 'unclassified';
			$typeLabel = $nodeType === 'unclassified' ? 'Unclassified' : ucfirst($nodeType);
			$label = qa_strlen($word) > 22 ? qa_substr($word, 0, 19) . '...' : $word;
			$bookUrl = $this->get_book_topic_url($word, $preferredExam);
			$titleText = $word . ' (' . $typeLabel . '; ' . (int)$node['count'] . ' questions)';
			if ($node['description'] !== '') {
				$titleText .= ' - ' . $node['description'];
			}
			$svg .= '<a class="qa-tt-graph-node qa-tt-tag-' . $nodeType . '" href="' . qa_path_html('tag/' . $word) . '">'
				. '<title>' . qa_html($titleText) . '</title>'
				. '<rect x="' . $position['x'] . '" y="' . $position['y'] . '" width="' . $nodeWidth . '" height="' . $nodeHeight . '" rx="5"></rect>'
				. '<text x="' . ($position['x'] + (int)($nodeWidth / 2)) . '" y="' . ($position['y'] + 23) . '" text-anchor="middle">'
				. qa_html($label) . '</text>'
				. '<text class="qa-tt-graph-type" x="' . ($position['x'] + (int)($nodeWidth / 2)) . '" y="' . ($position['y'] + 43) . '" text-anchor="middle">'
				. $typeLabel . '</text>'
				. '<text class="qa-tt-graph-count" x="' . ($position['x'] + (int)($nodeWidth / 2)) . '" y="' . ($position['y'] + 60) . '" text-anchor="middle">'
				. (int)$node['count'] . ' questions</text></a>';
			if ($bookUrl !== '') {
				$svg .= '<a class="qa-tt-book-node-link" href="' . $bookUrl . '" aria-label="Open ' . qa_html($word) . ' in the preferred exam book">'
					. '<text x="' . ($position['x'] + (int)($nodeWidth / 2)) . '" y="' . ($position['y'] + 82) . '" text-anchor="middle">Book notes</text></a>';
			}
		}

		return $svg . '</svg></div>';
	}
}