<?php
/*
	Question2Answer Tagging Tools plugin
	Copyright (C) 2011 Scott Vivian
	License: https://www.gnu.org/licenses/gpl.html
*/

require_once QA_HTML_THEME_LAYER_DIRECTORY . '/qa-tt-helper.php';

class qa_html_theme_layer extends qa_html_theme_base
{
	public function head_script()
	{
		qa_html_theme_base::head_script();
		if ($this->template === 'account') {
			$this->output_raw('<style>
				.qa-part-form-tt-preferred-exam::after {
					content: "";
					display: block;
					clear: both;
					height: 18px;
					margin: 24px 0;
					background: repeating-linear-gradient(135deg, #dcdce8 0, #dcdce8 8px, transparent 8px, transparent 16px);
				}
			</style>');
		}

		$isOwnProfile = $this->template === 'user'
			&& qa_is_logged_in()
			&& strcasecmp((string)qa_request_part(1), (string)qa_get_logged_in_handle()) === 0;
		$showTagToolsUi = $this->template === 'tags'
			|| $this->template === 'tag'
			|| (qa_request_part(0) === 'tag-edit' && qa_tt_helper::can_manage_tag_tools())
			|| qa_request() === 'tag-hierarchy';
		if ($showTagToolsUi) {
			$css = file_get_contents(QA_HTML_THEME_LAYER_DIRECTORY . '/tag-hierarchy.css');
			$js = file_get_contents(QA_HTML_THEME_LAYER_DIRECTORY . '/tag-hierarchy.js');
			$this->output_raw('<style>' . $css . '</style><script>' . $js . '</script>');
		}

		$userPoints = qa_get_logged_in_points();
		$userLevel = qa_get_logged_in_level();

		// skip JS if no permission to post
		if (qa_user_permit_error('permit_post_q') !== false)
			return;

		if (!$this->forbidNewTags($userPoints, $userLevel))
			return;

		$jsVars =
			'var taggingTools = {' .
			'separator: ' . (qa_opt('tag_separator_comma') ? qa_js(',') : qa_js(' ')) .
			', points: ' . qa_js(qa_opt('tagging_tools_rep')) .
			', minLength: ' . qa_js(qa_opt('tagging_tools_min_length')) .
			', maxLength: ' . qa_js(qa_opt('tagging_tools_max_length')) .
			', newTagErrorTemplate: ' . qa_js(qa_lang('taggingtools/tag_not_usable_js')) .
			', shortErrorTemplate: ' . qa_js(qa_lang('taggingtools/tag_too_short_js')) .
			', lengthErrorTemplate: ' . qa_js(qa_lang('taggingtools/tag_wrong_length_js')) .
			'};';

		$js = file_get_contents(QA_HTML_THEME_LAYER_DIRECTORY . '/tag-filter.js');
		$this->output_raw('<script>' . $jsVars . $js . '</script>');
	}

	public function main_parts($content)
	{
		if ($this->template === 'tags') {
			$content = ['custom_tag_quick_search' => $this->tagSearchMarkup()] + $content;
		} elseif (qa_request_part(0) === 'tag-edit' && isset($content['form'])) {
			$tagPanels = [];
			if (qa_tt_helper::can_manage_tag_tools()) {
				$tagPanels['custom_tag_tools'] = $this->tagToolsMarkup(qa_request_part(1));
			}
			if (qa_get_logged_in_level() >= QA_USER_LEVEL_ADMIN) {
				$parentEditor = $this->parentEditorMarkup(qa_request_part(1));
				if ($parentEditor !== '') {
					$tagPanels['custom_tag_parents'] = $parentEditor;
				}
			}
			$content = $tagPanels + $content;
		} elseif ($this->template === 'tag') {
			$description = $this->tagDescriptionMarkup(qa_request_part(1));
			$tagChildren = $this->tagChildrenMarkup(qa_request_part(1));
			$tagContent = [
				'custom_tag_hierarchy_link' => '<p class="qa-tt-tag-hierarchy-link"><a href="' . qa_path_html('tag-hierarchy') . '">View related tag hierarchy</a></p>',
			];
			if ($description !== '') {
				$tagContent['custom_tag_description'] = $description;
			}
			if ($tagChildren !== '') {
				$tagContent['custom_tag_children'] = $tagChildren;
			}
			$content = $tagContent + $content;
		}

		qa_html_theme_base::main_parts($content);
	}

	private function tagDescriptionMarkup($tag)
	{
		qa_tt_helper::ensure_hierarchy_table();
		$word = qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT wordid, word FROM ^words WHERE word = $ AND tagcount > 0 LIMIT 1',
			$tag
		), true);
		if (!$word) {
			return '';
		}
		$description = qa_db_read_one_value(qa_db_query_sub(
			'SELECT description FROM ^tag_descriptions WHERE wordid = #',
			(int)$word['wordid']
		), true);
		return $description
			? '<section class="qa-tt-subject-description"><strong>' . qa_html($word['word']) . ':</strong> ' . qa_html($description) . '</section>'
			: '';
	}

	private function tagChildrenMarkup($tag)
	{
		qa_tt_helper::ensure_hierarchy_table();
		$rows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT child.word, child.tagcount, description.description '
			. 'FROM ^words parent '
			. 'JOIN ^tag_types parent_type ON parent_type.wordid = parent.wordid AND parent_type.tag_type <> "auxiliary" '
			. 'JOIN ^tag_hierarchy h ON h.parent_wordid = parent.wordid '
			. 'JOIN ^words child ON child.wordid = h.child_wordid AND child.tagcount > 0 '
			. 'LEFT JOIN ^tag_types child_type ON child_type.wordid = child.wordid '
			. 'LEFT JOIN ^tag_descriptions description ON description.wordid = child.wordid '
			. 'WHERE parent.word = $ AND COALESCE(child_type.tag_type, "unclassified") <> "auxiliary" '
			. 'ORDER BY child.word',
			strtolower(trim((string)$tag))
		));
		if (!$rows) {
			return '';
		}

		$html = '<section class="qa-tt-tag-children"><h2>Child tags</h2><ul>';
		foreach ($rows as $row) {
			$word = (string)$row['word'];
			$description = trim((string)$row['description']);
			$html .= '<li><a href="' . qa_path_html('tag/' . $word) . '"'
				. ($description !== '' ? ' title="' . qa_html($description) . '"' : '')
				. '>' . qa_html($word) . '</a> <span class="qa-tt-child-count">' . (int)$row['tagcount'] . '</span>';
			$html .= '</li>';
		}
		return $html . '</ul></section>';
	}

	private function tagToolsMarkup($tag)
	{
		$tag = trim((string)$tag);
		if ($tag === '') {
			return '';
		}
		qa_tt_helper::ensure_hierarchy_table();
		$word = qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT wordid, word FROM ^words WHERE word = $ AND tagcount > 0 LIMIT 1',
			$tag
		), true);
		if (!$word) {
			return '';
		}
		$type = qa_db_read_one_value(qa_db_query_sub(
			'SELECT tag_type FROM ^tag_types WHERE wordid = #',
			(int)$word['wordid']
		), true);
		$isSubject = $type === 'subject';
		$description = qa_db_read_one_value(qa_db_query_sub(
			'SELECT description FROM ^tag_descriptions WHERE wordid = #',
			(int)$word['wordid']
		), true);
		$tagHtml = qa_html($word['word']);
		$securityCode = qa_html(qa_get_form_security_code('tagging-tools-metadata'));
		$html = '<section class="qa-tt-tag-tools">'
			. '<h2>Tag tools</h2>'
			. '<div class="qa-tt-ai-suggestion" data-endpoint="' . qa_path_html('tag-ai-suggest') . '" data-tag="' . $tagHtml . '" data-code="' . $securityCode . '">'
			. '<button type="button" data-generate-tag-suggestion>' . ($isSubject ? 'Suggest name and description' : 'Suggest canonical name') . '</button>'
			. '<span class="qa-tt-tag-tools-status" role="status" aria-live="polite"></span>'
			. '</div>'
			. '<form class="qa-tt-rename-form" action="' . qa_path_html('ajax-tagging-tools') . '" '
			. 'data-code="' . $securityCode . '" data-complete-base="' . qa_path_html('tag-edit') . '" method="post">'
			. '<input type="hidden" name="action" value="rename-tag">'
			. '<input type="hidden" name="code" value="' . $securityCode . '">'
			. '<input type="hidden" name="rename_from" value="' . $tagHtml . '">'
			. '<label for="qa-tt-rename-to">Rename tag</label>'
			. '<input id="qa-tt-rename-to" name="rename_to" type="text" maxlength="80" placeholder="canonical-tag-name" required>'
			. '<button type="button" data-start-tag-rename>Rename and update questions</button>'
			. '<span class="qa-tt-rename-status" role="status" aria-live="polite"></span>'
			. '</form>';
		if ($isSubject) {
			$html .= '<form class="qa-tt-description-form" action="' . qa_path_html('tag-hierarchy') . '" method="post">'
				. '<input type="hidden" name="code" value="' . $securityCode . '">'
				. '<input type="hidden" name="tag" value="' . $tagHtml . '">'
				. '<label for="qa-tt-description">Short subject description</label>'
				. '<textarea id="qa-tt-description" name="description" maxlength="250" rows="2" placeholder="A concise definition of this tag">'
				. qa_html($description ?: '') . '</textarea>'
				. '<button type="submit" name="save_tag_description" value="1">Save description</button>'
				. '</form>';
		}
		return $html . '</section>';
	}

	public function doctype()
	{
		if ($this->template === 'account' && qa_is_logged_in()) {
			$this->content['form_tt_preferred_exam'] = $this->preferredExamForm();
		}

		qa_html_theme_base::doctype();
	}

	private function preferredExamForm()
	{
		require_once QA_INCLUDE_DIR . 'db/metas.php';
		$selected = qa_tt_helper::get_preferred_exam();

		$options = [];
		foreach (qa_tt_helper::preferred_exam_options() as $key => $option) {
			$options[$key] = qa_html($option['label']);
		}

		return [
			'tags' => 'method="post" action="' . qa_path_html('tag-profile-preference') . '"',
			'style' => 'wide',
			'title' => 'Preferred exam book',
			'fields' => [
				[
					'type' => 'select',
					'label' => 'Link topic tags to',
					'tags' => 'name="preferred_exam"',
					'options' => $options,
					'value' => $options[$selected] ?? '',
				],
			],
			'buttons' => [
				['label' => qa_lang_html('admin/save_options_button')],
			],
			'hidden' => [
				'code' => qa_get_form_security_code('tag-profile-preference'),
				'save_preferred_exam' => '1',
			],
		];
	}

	private function tagSearchMarkup()
	{
		return '<section class="qa-tt-tag-search" data-endpoint="' . qa_path_html('tag-quick-search') . '">'
			. '<label for="qa-tt-tag-search-input">Find a tag</label>'
			. '<input id="qa-tt-tag-search-input" class="qa-tt-search-input" type="search" autocomplete="off" placeholder="Type a tag name">'
			. '<div class="qa-tt-search-results" role="listbox" aria-live="polite"></div>'
			. '<a class="qa-tt-hierarchy-link" href="' . qa_path_html('tag-hierarchy') . '">View tag hierarchy</a>'
			. '</section>';
	}

	private function parentEditorMarkup($tag)
	{
		if (!is_string($tag) || $tag === '') {
			return '';
		}

		qa_tt_helper::ensure_hierarchy_table();
		$child = qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT wordid, word FROM ^words WHERE word = $ AND tagcount > 0 LIMIT 1',
			$tag
		));
		if (!$child) {
			return '';
		}

		$parents = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT parent.word FROM ^tag_hierarchy h '
			. 'JOIN ^words child ON child.wordid = h.child_wordid '
			. 'JOIN ^words parent ON parent.wordid = h.parent_wordid '
			. 'LEFT JOIN ^tag_types parent_type ON parent_type.wordid = parent.wordid '
			. 'WHERE child.wordid = # AND parent.tagcount > 0 '
			. 'AND COALESCE(parent_type.tag_type, "unclassified") <> "auxiliary" ORDER BY parent.word',
			$child['wordid']
		));
		$typeRow = qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT tag_type FROM ^tag_types WHERE wordid = #',
			$child['wordid']
		), true);
		$tagType = $typeRow['tag_type'] ?? 'unclassified';

		$html = '<section class="qa-tt-parent-editor">'
			. '<h2>Parent tags</h2>'
			. '<p>Select one or more broader tags. The graph shows arrows from parent to child.</p>'
			. '<form method="post" action="' . qa_path_html('tag-hierarchy') . '">'
			. '<input type="hidden" name="code" value="' . qa_html(qa_get_form_security_code('tag-hierarchy')) . '">'
			. '<input type="hidden" name="child_tag" value="' . qa_html($child['word']) . '">'
			. '<label for="qa-tt-tag-type">Tag classification</label>'
			. '<select id="qa-tt-tag-type" name="tag_type">'
			. '<option value="unclassified"' . ($tagType === 'unclassified' ? ' selected' : '') . '>Unclassified</option>'
			. '<option value="subject"' . ($tagType === 'subject' ? ' selected' : '') . '>Subject / topic</option>'
			. '<option value="auxiliary"' . ($tagType === 'auxiliary' ? ' selected' : '') . '>Auxiliary</option>'
			. '</select>';

		if ($tagType === 'auxiliary') {
			$html .= '<p>This tag is classified as auxiliary and is excluded from the topic hierarchy.</p>';
		} else {
			$html .= '<label for="qa-tt-parent-search">Search parent tags</label>'
				. '<input id="qa-tt-parent-search" class="qa-tt-search-input" type="search" autocomplete="off" '
				. 'data-endpoint="' . qa_path_html('tag-quick-search') . '" data-child="' . qa_html($child['word']) . '" placeholder="Type a tag name">'
				. '<div class="qa-tt-search-results" role="listbox" aria-live="polite"></div>'
				. '<div class="qa-tt-parent-selected" aria-label="Selected parent tags">';

			foreach ($parents as $parent) {
				$escaped = qa_html($parent['word']);
				$html .= '<span class="qa-tt-parent-chip">'
					. '<input type="hidden" name="parent_tags[]" value="' . $escaped . '">'
					. '<span>' . $escaped . '</span>'
					. '<button type="button" data-remove-parent aria-label="Remove ' . $escaped . '">Remove</button>'
					. '</span>';
			}
			$html .= '</div>';
		}

		$html .= '<button type="submit" name="save_tag_parents" value="1">Save tag details</button>'
			. '</form></section>';

		return $html;
	}

	private function forbidNewTags($userPoints, $userLevel)
	{
		$qEditForm = $this->template == 'ask' || isset($this->content['form_q_edit']);

		return
			$qEditForm &&
			qa_opt('tagging_tools_prevent') &&
			$userPoints < (int) qa_opt('tagging_tools_rep') &&
			$userLevel < QA_USER_LEVEL_EXPERT;
	}
}
