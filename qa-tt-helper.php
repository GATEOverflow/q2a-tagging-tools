<?php
/*
	Question2Answer Tagging Tools plugin
	Copyright (C) 2011 Scott Vivian
	License: https://www.gnu.org/licenses/gpl.html
*/

// Tagging Tools helper functions
class qa_tt_helper
{
	public static function ensure_hierarchy_table()
	{
		static $ready = false;
		if ($ready) {
			return;
		}

		qa_db_query_sub(
			'CREATE TABLE IF NOT EXISTS ^tag_hierarchy ('
			. 'parent_wordid INT UNSIGNED NOT NULL, '
			. 'child_wordid INT UNSIGNED NOT NULL, '
			. 'PRIMARY KEY (child_wordid, parent_wordid), '
			. 'KEY parent_wordid (parent_wordid)'
			. ') ENGINE=InnoDB'
		);
		qa_db_query_sub(
			'CREATE TABLE IF NOT EXISTS ^tag_types ('
			. 'wordid INT UNSIGNED NOT NULL, '
			. 'tag_type ENUM("subject", "auxiliary", "unclassified") NOT NULL, '
			. 'source VARCHAR(24) NOT NULL DEFAULT "admin", '
			. 'PRIMARY KEY (wordid)'
			. ') ENGINE=InnoDB'
		);
		qa_db_query_sub(
			'CREATE TABLE IF NOT EXISTS ^tag_descriptions ('
			. 'wordid INT UNSIGNED NOT NULL, '
			. 'description VARCHAR(500) NOT NULL, '
			. 'source VARCHAR(24) NOT NULL DEFAULT "manual", '
			. 'updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (wordid)'
			. ') ENGINE=InnoDB'
		);

		if ((int)qa_opt('tagging_tools_taxonomy_seed_version') < 6) {
			$auxiliaryTags = [
				'normal', 'easy', 'difficult', 'marks-to-all', 'numerical-answers',
				'descriptive', 'debated', '1-mark', '2-marks', 'one-mark', 'two-marks',
				'multiple-selects', 'true-false', 'match-the-following', 'proof',
				'fill-in-the-blanks',
			];
			$quotedTags = array_map(function ($tag) {
				return "'" . qa_db_escape_string($tag) . "'";
			}, $auxiliaryTags);
			qa_db_query_sub(
				'INSERT IGNORE INTO ^tag_types (wordid, tag_type, source) '
				. 'SELECT wordid, "auxiliary", "q2a-book" FROM ^words '
				. 'WHERE tagcount > 0 AND word IN (' . implode(',', $quotedTags) . ')'
			);

			$subjectCategoryIds = [
				2, 12, 13, 14, 15, 16, 17, 18, 19, 22, 25, 26, 27, 29, 33, 35, 36, 37,
				81, 82, 83, 84, 85, 87, 88, 91, 92, 93, 94, 95, 96, 97, 99, 106, 108,
				109, 110, 111, 112, 113, 116, 117, 118, 119, 121, 122, 123,
			];
			$categoryIds = implode(',', array_map('intval', $subjectCategoryIds));
			qa_db_query_sub(
				'INSERT IGNORE INTO ^tag_types (wordid, tag_type, source) '
				. 'SELECT w.wordid, "subject", "q2a-book" FROM ^categories c '
				. 'JOIN ^words w ON w.word = c.tags '
				. 'WHERE c.categoryid IN (' . $categoryIds . ') AND w.tagcount > 0'
			);

			$topicMappings = [
				['algorithms', 'sorting'], ['algorithms', 'graph-algorithms'], ['algorithms', 'search-algorithms'],
				['sorting', 'quick-sort'], ['sorting', 'merge-sort'], ['sorting', 'insertion-sort'],
				['sorting', 'bubble-sort'], ['sorting', 'selection-sort'], ['sorting', 'heap-sort'],
				['sorting', 'radix-sort'], ['sorting', 'bucket-sort'], ['search-algorithms', 'binary-search'],
				['engineering-mathematics', 'linear-algebra'], ['engineering-mathematics', 'calculus'],
				['engineering-mathematics', 'probability'], ['aptitude', 'quantitative-aptitude'],
				['aptitude', 'verbal-aptitude'], ['aptitude', 'analytical-aptitude'], ['aptitude', 'spatial-aptitude'],
				['mathematics', 'linear-algebra'], ['mathematics', 'calculus'], ['mathematics', 'probability'],
				['mathematics', 'discrete-mathematics'], ['mathematics', 'optimization'],
				['general-aptitude', 'quantitative-aptitude'], ['general-aptitude', 'verbal-aptitude'],
				['general-aptitude', 'analytical-aptitude'], ['general-aptitude', 'spatial-aptitude'],
				['programming', 'programming-in-c'], ['programming', 'programming-in-python'],
				['discrete-mathematics', 'mathematical-logic'], ['discrete-mathematics', 'set-theory&algebra'],
				['discrete-mathematics', 'combinatory'], ['discrete-mathematics', 'graph-theory'],
				['theory-of-computation', 'finite-automata'], ['theory-of-computation', 'context-free-grammar'],
				['theory-of-computation', 'regular-grammar'], ['theory-of-computation', 'turing-machine'],
				['data-structures', 'binary-tree'], ['data-structures', 'binary-search-tree'],
				['data-structures', 'avl-tree'], ['data-structures', 'b-tree'], ['data-structures', 'hash-table'],
				['compiler-design', 'lexical-analysis'], ['compiler-design', 'syntax-analysis'],
				['compiler-design', 'parsing'], ['compiler-design', 'code-generation'],
				['operating-system', 'process-scheduling'], ['operating-system', 'virtual-memory'],
				['operating-system', 'paging'], ['operating-system', 'semaphore'],
				['computer-networks', 'tcp'], ['computer-networks', 'udp'], ['computer-networks', 'routing'],
				['computer-networks', 'subnetting'], ['digital-logic', 'boolean-algebra'],
				['digital-logic', 'flip-flops'], ['digital-logic', 'k-map'],
				['co-and-architecture', 'cache-memory'], ['co-and-architecture', 'pipelining'],
				['databases', 'relational-algebra'], ['databases', 'sql'], ['databases', 'database-normalization'],
				['graph-algorithms', 'topological-sort'],
				['database-normalization', '2nf'], ['database-normalization', '3nf'],
				['database-normalization', '4nf'], ['database-normalization', 'bcnf'],
				['database-normalization', 'normal-forms'], ['database-normalization', 'functional-dependency'],
				['database-normalization', 'decomposition'], ['database-normalization', 'canonical-normal-form'],
				['database-normalization', 'redundancy'],
				['bcnf', 'bcnf-decomposition'], ['3nf', '3nf-decomposition'],
				['2nf', 'partial-dependency'], ['3nf', 'transitive-dependency'],
				['4nf', 'multivalued-dependency-4nf'],
				['decomposition', 'lossless-decomposition'], ['decomposition', 'dependency-preserving'],
				['decomposition', 'lossless-join'],
				['functional-dependency', 'candidate-key'], ['functional-dependency', 'super-key'],
				['functional-dependency', 'canonical-cover'], ['functional-dependency', 'minimal-cover'],
				['functional-dependency', 'function-closure'], ['functional-dependency', 'armstrong-axioms'],
				['algorithms', 'time-complexity'], ['algorithms', 'asymptotic-notations'],
				['algorithms', 'recurrence-relation'], ['algorithms', 'minimum-spanning-tree'],
				['algorithms', 'algorithm-design'], ['algorithms', 'dynamic-programming'],
				['algorithms', 'hashing'], ['algorithms', 'master-theorem'],
				['algorithms', 'dijkstras-algorithm'], ['algorithms', 'shortest-path'],
				['compiler-design', 'lr-parser'], ['compiler-design', 'syntax-directed-translation'],
				['compiler-design', 'first-and-follow'], ['compiler-design', 'll-parser'],
				['compiler-design', 'compiler-tokenization'], ['compiler-design', 'intermediate-code'],
				['compiler-design', 'code-optimization'], ['compiler-design', 'runtime-environment'],
				['compiler-design', 'three-address-code'], ['compiler-design', 'left-recursion'],
				['co-and-architecture', 'addressing-modes'], ['co-and-architecture', 'dma'],
				['co-and-architecture', 'memory-interfacing'], ['co-and-architecture', 'instruction-format'],
				['co-and-architecture', 'machine-instruction'], ['co-and-architecture', 'microprogramming'],
				['co-and-architecture', 'interrupts'], ['co-and-architecture', 'effective-memory-access'],
				['co-and-architecture', 'branch-conditional-instructions'], ['co-and-architecture', 'multilevel-cache'],
				['operating-system', 'process-synchronization'],
				['operating-system', 'deadlock-prevention-avoidance-detection'],
				['operating-system', 'memory-management'], ['operating-system', 'file-system'],
				['operating-system', 'page-replacement'], ['operating-system', 'disk-scheduling'],
				['operating-system', 'fork-system-call'], ['operating-system', 'threads'],
				['operating-system', 'resource-allocation'],
				['databases', 'transaction-and-concurrency'], ['databases', 'er-diagram'],
				['databases', 'indexing'], ['databases', 'b-tree'], ['databases', 'relational-model'],
				['databases', 'conflict-serializable'], ['databases', 'er-to-relational'],
				['databases', 'relational-calculus'],
				['theory-of-computation', 'regular-expression'], ['theory-of-computation', 'regular-language'],
				['theory-of-computation', 'decidability'], ['theory-of-computation', 'context-free-language'],
				['theory-of-computation', 'recursive-and-recursively-enumerable-languages'],
				['theory-of-computation', 'pushdown-automata'], ['theory-of-computation', 'minimal-state-automata'],
				['theory-of-computation', 'closure-property'], ['theory-of-computation', 'pumping-lemma'],
				['computer-networks', 'sliding-window'], ['computer-networks', 'congestion-control'],
				['computer-networks', 'network-security'], ['computer-networks', 'ip-addressing'],
				['computer-networks', 'ethernet'], ['computer-networks', 'csma-cd'],
				['computer-networks', 'fragmentation'], ['computer-networks', 'application-layer-protocols'],
				['computer-networks', 'transport-layer'], ['computer-networks', 'network-protocols'],
				['computer-networks', 'network-addressing'], ['computer-networks', 'stop-and-wait'],
				['digital-logic', 'number-representation'], ['digital-logic', 'digital-counter'],
				['digital-logic', 'multiplexer'], ['digital-logic', 'sequential-circuit'],
				['digital-logic', 'flip-flop'], ['digital-logic', 'digital-circuits'],
				['digital-logic', 'circuit-output'], ['digital-logic', 'combinational-circuit'],
				['digital-logic', 'number-system'], ['digital-logic', 'ieee-representation'],
				['digital-logic', 'adder'], ['digital-logic', 'prime-implicants'],
				['probability', 'conditional-probability'], ['probability', 'random-variable'],
				['probability', 'statistics'], ['probability', 'expectation'],
				['probability', 'independent-events'], ['probability', 'uniform-distribution'],
				['probability', 'binomial-distribution'], ['probability', 'poisson-distribution'],
				['probability', 'normal-distribution'], ['probability', 'exponential-distribution'],
				['probability', 'variance'],
				['linear-algebra', 'matrix'], ['linear-algebra', 'eigen-value'],
				['linear-algebra', 'system-of-equations'], ['linear-algebra', 'determinant'],
				['linear-algebra', 'vector-space'], ['linear-algebra', 'rank-of-matrix'],
				['linear-algebra', 'eigen-vector'], ['linear-algebra', 'lu-decomposition'],
				['linear-algebra', 'singular-value-decomposition'], ['linear-algebra', 'linear-transformations'],
				['calculus', 'limits'], ['calculus', 'maxima-minima'], ['calculus', 'differentiation'],
				['calculus', 'integration'], ['calculus', 'continuity'], ['calculus', 'definite-integral'],
				['calculus', 'real-analysis'], ['calculus', 'continuity-and-differentiability'],
				['calculus', 'differential-equation'], ['calculus', 'mean-value-theorem'],
				['calculus', 'convergence'], ['calculus', 'sequence-series'],
				['discrete-mathematics', 'group-theory'], ['discrete-mathematics', 'functions'],
				['discrete-mathematics', 'relations'], ['discrete-mathematics', 'counting'],
				['discrete-mathematics', 'propositional-logic'], ['discrete-mathematics', 'set-theory'],
				['discrete-mathematics', 'first-order-logic'], ['discrete-mathematics', 'generating-functions'],
				['discrete-mathematics', 'partial-order'], ['discrete-mathematics', 'pigeonhole-principle'],
				['data-structures', 'linked-list'], ['data-structures', 'binary-heap'],
				['data-structures', 'stack'], ['data-structures', 'queue'], ['data-structures', 'tree'],
				['data-structures', 'hashing'], ['data-structures', 'array'],
				['data-structures', 'tree-traversal'], ['data-structures', 'infix-prefix'],
				['data-structures', 'priority-queue'],
				['artificial-intelligence', 'bayesian-network'], ['artificial-intelligence', 'neural-network'],
				['artificial-intelligence', 'search-algorithms'], ['artificial-intelligence', 'propositional-logic'],
				['artificial-intelligence', 'machine-learning'], ['artificial-intelligence', 'heuristics'],
				['artificial-intelligence', 'fuzzy-set'], ['artificial-intelligence', 'genetic-algorithms'],
				['artificial-intelligence', 'markov-blanket'], ['artificial-intelligence', 'alpha-beta-pruning'],
				['artificial-intelligence', 'minimax-procedure'],
				['machine-learning', 'linear-regression'], ['machine-learning', 'support-vector-machine'],
				['machine-learning', 'cross-validation'], ['machine-learning', 'gradient-descent'],
				['machine-learning', 'bias-variance-tradeoff'], ['machine-learning', 'decision-trees'],
				['machine-learning', 'principal-component-analysis'], ['machine-learning', 'regularization'],
				['machine-learning', 'logistic-regression'], ['machine-learning', 'perceptron'],
				['machine-learning', 'clustering'], ['machine-learning', 'neural-network'],
				['machine-learning', 'underfitting-overfitting'], ['machine-learning', 'multiclass-logistic-regression'],
				['data-mining-and-warehousing', 'data-mining'], ['data-mining-and-warehousing', 'data-warehousing'],
				['data-mining-and-warehousing', 'olap'], ['data-mining-and-warehousing', 'knowledge-representation'],
				['data-mining-and-warehousing', 'data-cube'], ['data-mining-and-warehousing', 'association-discovery'],
				['data-mining-and-warehousing', 'k-means-clustering'], ['data-mining-and-warehousing', 'expert-system'],
				['verbal-aptitude', 'most-appropriate-word'], ['verbal-aptitude', 'passage-reading'],
				['verbal-aptitude', 'english-grammar'], ['verbal-aptitude', 'verbal-reasoning'],
				['verbal-aptitude', 'word-pairs'], ['verbal-aptitude', 'word-meaning'],
				['verbal-aptitude', 'synonyms'], ['verbal-aptitude', 'tenses'],
				['verbal-aptitude', 'prepositions'], ['verbal-aptitude', 'grammatical-error'],
				['verbal-aptitude', 'antonyms'],
				['quantitative-aptitude', 'percentage'], ['quantitative-aptitude', 'number-system'],
				['quantitative-aptitude', 'ratio-proportion'], ['quantitative-aptitude', 'probability'],
				['quantitative-aptitude', 'speed-time-distance'], ['quantitative-aptitude', 'work-time'],
				['quantitative-aptitude', 'geometry'], ['quantitative-aptitude', 'profit-loss'],
				['quantitative-aptitude', 'algebra'], ['quantitative-aptitude', 'sequence-series'],
				['quantitative-aptitude', 'logarithms'], ['quantitative-aptitude', 'permutation-and-combination'],
				['quantitative-aptitude', 'combinatory'], ['quantitative-aptitude', 'data-interpretation'],
				['spatial-aptitude', 'paper-folding'], ['spatial-aptitude', 'patterns-in-three-dimensions'],
				['spatial-aptitude', 'patterns-in-two-dimensions'], ['spatial-aptitude', 'counting-figure'],
				['spatial-aptitude', 'mirror-image'], ['spatial-aptitude', 'image-rotation'],
				['spatial-aptitude', 'paper-cutting'], ['spatial-aptitude', 'assembling-figure'],
				['spatial-aptitude', 'transformation-of-shapes-mirroring'], ['spatial-aptitude', 'direction-sense'],
				['spatial-aptitude', 'scaling'], ['spatial-aptitude', 'rotation-of-shapes'],
				['spatial-aptitude', 'two-dimensional-figure'],
				['analytical-aptitude', 'logical-reasoning'], ['analytical-aptitude', 'sequence-series'],
				['analytical-aptitude', 'family-relationship'], ['analytical-aptitude', 'statements-follow'],
				['analytical-aptitude', 'direction-sense'], ['analytical-aptitude', 'round-table-arrangement'],
				['analytical-aptitude', 'seating-arrangement'], ['analytical-aptitude', 'number-series'],
				['analytical-aptitude', 'logic-puzzle'], ['analytical-aptitude', 'clock-time'],
				['analytical-aptitude', 'code-language'], ['analytical-aptitude', 'age-relation'],
				['analytical-aptitude', 'venn-diagram'],
				['programming-in-c', 'pointers'], ['programming-in-c', 'array'],
				['programming-in-c', 'recursion'], ['programming-in-c', 'array-of-pointers'],
				['programming-in-c', 'structure'], ['programming-in-c', 'functions'],
				['programming-in-c', 'loop'], ['programming-in-c', 'parameter-passing'],
				['programming-in-c', 'storage-classes-in-c'], ['programming-in-c', 'linked-list'],
				['programming-in-python', 'list'], ['programming-in-python', 'strings'],
				['programming-in-python', 'conditional-statements'], ['programming-in-python', 'for-loop'],
				['programming-in-python', 'loop'], ['programming-in-python', 'type-conversion'],
				['programming-in-python', 'boolean-logic'], ['programming-in-python', 'bitwise-operations'],
				['computer-networks', 'circuit-switching'], ['computer-networks', 'packet-switching'],
				['computer-networks', 'network-protocols'], ['network-protocols', 'routing-protocols'],
				['routing', 'distance-vector-routing'], ['routing', 'link-state-routing'], ['routing', 'routing-algorithm'],
				['linear-algebra', 'eigenvalues-and-eigenvectors'], ['linear-algebra', 'matrix-eigenvector'],
				['operating-system', 'process'], ['computer-networks', 'medium-access-control'],
				['computer-networks', 'bridges-switches'], ['computer-networks', 'ip'],
				['computer-networks', 'ip-addressing'], ['computer-networks', 'ip-datagram'],
				['computer-networks', 'ip-fragmentation'], ['computer-networks', 'ip-hearder'],
				['computer-networks', 'ip-packet'], ['computer-networks', 'ipv6'],
				['computer-networks', 'rip'],
				['computer-networks', 'tcp-ip-model'], ['computer-networks', 'tcp-ip-suit-protocols'],
				['computer-networks', 'basics-of-ip-support-protocols'],
			];
			$mappingSelects = [];
			foreach ($topicMappings as $mapping) {
				$parent = "'" . qa_db_escape_string($mapping[0]) . "'";
				$child = "'" . qa_db_escape_string($mapping[1]) . "'";
				$mappingSelects[] = 'SELECT ' . $parent . ' AS parent_word, ' . $child . ' AS child_word';
			}
			qa_db_query_sub(
				'INSERT IGNORE INTO ^tag_hierarchy (parent_wordid, child_wordid) '
				. 'SELECT parent.wordid, child.wordid FROM (' . implode(' UNION ALL ', $mappingSelects) . ') mapping '
				. 'JOIN ^words parent ON parent.word = mapping.parent_word AND parent.tagcount > 0 '
				. 'JOIN ^words child ON child.word = mapping.child_word AND child.tagcount > 0'
			);
			qa_db_query_sub(
				'INSERT IGNORE INTO ^tag_types (wordid, tag_type, source) '
				. 'SELECT DISTINCT w.wordid, "subject", "curated-topic-map" FROM ^words w '
				. 'JOIN (SELECT parent_wordid AS wordid FROM ^tag_hierarchy UNION SELECT child_wordid FROM ^tag_hierarchy) related '
				. 'ON related.wordid = w.wordid'
			);
			qa_opt('tagging_tools_taxonomy_seed_version', 6);
		}
		$ready = true;
	}

	public static function can_manage_tag_tools()
	{
		$minimum = (int)qa_opt('tagging_tools_manage_level');
		if (!in_array($minimum, [QA_USER_LEVEL_MODERATOR, QA_USER_LEVEL_ADMIN, QA_USER_LEVEL_SUPER], true)) {
			$minimum = QA_USER_LEVEL_MODERATOR;
		}
		return qa_get_logged_in_level() >= $minimum;
	}

	public static function get_preferred_exam()
	{
		$options = self::preferred_exam_options();
		$default = (string)key($options);
		if (!qa_is_logged_in()) {
			return $default;
		}
		require_once QA_INCLUDE_DIR . 'db/metas.php';
		$exam = qa_db_usermeta_get((int)qa_get_logged_in_userid(), 'tagging_tools_preferred_exam');
		return isset($options[$exam]) ? $exam : $default;
	}

	public static function preferred_exam_options()
	{
		if (QA_MYSQL_TABLE_PREFIX !== 'qa_') {
			$books = [];
			if (function_exists('qa_book_get')) {
				foreach (array_filter(array_map('trim', explode("\n", (string)qa_book_get('book_viewer_allowed_books')))) as $path) {
					$books[] = basename($path, '.html');
				}
			}
			return ['site' => ['label' => qa_opt('site_title'), 'books' => $books]];
		}
		return [
			'gate' => [
				'label' => 'GATE CSE',
				'books' => ['book_filter1_volume1', 'book_filter1_volume2', 'book_filter1_volume3', 'book_gate_em'],
			],
			'gate-da' => ['label' => 'GATE Data Science and AI', 'books' => ['book_gate_da']],
			'nielit' => ['label' => 'NIELIT', 'books' => ['book_filter4']],
			'tifr-cs' => ['label' => 'TIFR CS', 'books' => ['book_filter5']],
			'ugcnet-cse' => ['label' => 'UGC NET CSE', 'books' => ['book_filter6']],
		];
	}

	public static function generate_tag_ai_suggestion(string $tag): array
	{
		$apiKey = self::gemini_api_key();
		if (!$apiKey) {
			return ['error' => 'AI suggestions are unavailable because no Gemini API key is configured.'];
		}

		$word = qa_db_read_one_assoc(qa_db_query_sub(
			'SELECT wordid, word, tagcount FROM ^words WHERE word = $ AND tagcount > 0 LIMIT 1',
			$tag
		), true);
		if (!$word) {
			return ['error' => 'This tag is no longer active.'];
		}

		$relations = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT parent.word AS parent_word, child.word AS child_word '
			. 'FROM ^tag_hierarchy h '
			. 'JOIN ^words parent ON parent.wordid = h.parent_wordid '
			. 'JOIN ^words child ON child.wordid = h.child_wordid'
		));
		$parents = [];
		$children = [];
		$parentsByChild = [];
		foreach ($relations as $relation) {
			$parentsByChild[$relation['child_word']][] = $relation['parent_word'];
			if ($relation['child_word'] === $word['word']) {
				$parents[] = $relation['parent_word'];
			} else {
				$children[] = $relation['child_word'];
			}
		}
		$ancestry = [];
		$pending = $parents;
		$seen = [$word['word'] => true];
		while ($pending) {
			$parent = array_shift($pending);
			if (isset($seen[$parent])) {
				continue;
			}
			$seen[$parent] = true;
			$ancestry[] = $parent;
			foreach ($parentsByChild[$parent] ?? [] as $ancestor) {
				$pending[] = $ancestor;
			}
		}

		$categories = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT child.title, parent.title AS parent_title FROM ^categories child '
			. 'LEFT JOIN ^categories parent ON parent.categoryid = child.parentid '
			. 'WHERE child.tags = $',
			$word['word']
		));
		$categoryContext = [];
		foreach ($categories as $category) {
			$categoryContext[] = !empty($category['parent_title'])
				? $category['parent_title'] . ': ' . $category['title']
				: $category['title'];
		}
		$subjectContext = array_values(array_unique(array_merge($categoryContext, $ancestry)));

		$prompt = "You help maintain a Q&A tag taxonomy. Suggest a short, accurate tag description and, only if clearly warranted, a canonical replacement slug.\n"
			. 'Tag: ' . $word['word'] . "\n"
			. 'Subject/category context: ' . implode(' > ', $subjectContext) . "\n"
			. 'Direct parent tags: ' . implode(', ', $parents) . "\n"
			. 'Child tags: ' . implode(', ', $children) . "\n\n"
			. "Return JSON only with keys rename_to and description. Use a lowercase hyphenated slug for rename_to. Return an empty rename_to if the current name is already clear and canonical; do not broaden or change the concept. Keep description to one sentence of at most 25 words, defining the concept without exam/year metadata.";
		$payload = [
			'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
			'generationConfig' => [
				'temperature' => 0.1,
				'maxOutputTokens' => 300,
				'responseMimeType' => 'application/json',
			],
		];
		$url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST => true,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
			CURLOPT_POSTFIELDS => json_encode($payload),
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 35,
		]);
		$response = curl_exec($ch);
		$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = curl_error($ch);
		curl_close($ch);
		if ($error || $httpCode !== 200 || !$response) {
			return ['error' => 'The AI suggestion could not be generated. Try again later.'];
		}

		$decoded = json_decode($response, true);
		$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
		$suggestion = json_decode($text, true);
		if (!is_array($suggestion)) {
			return ['error' => 'The AI returned an unreadable suggestion. Try again.'];
		}

		$renameTo = strtolower(trim((string)($suggestion['rename_to'] ?? '')));
		if ($renameTo !== '' && !preg_match('/^[a-z0-9][a-z0-9&_-]{0,79}$/', $renameTo)) {
			$renameTo = '';
		}
		$description = trim(strip_tags((string)($suggestion['description'] ?? '')));
		if (qa_strlen($description) > 250) {
			$description = qa_substr($description, 0, 250);
		}
		return ['rename_to' => $renameTo, 'description' => $description];
	}

	public static function generate_tag_descriptions_batch(array $items): array
	{
		$apiKey = self::gemini_api_key();
		if (!$apiKey) {
			return ['error' => 'Gemini API key is not configured.'];
		}
		$items = array_slice($items, 0, 20);
		$promptItems = [];
		foreach ($items as $item) {
			$promptItems[] = [
				'tag' => (string)($item['tag'] ?? ''),
				'site' => (string)($item['site'] ?? ''),
				'category' => (string)($item['category'] ?? ''),
				'parent_tags' => array_values($item['parents'] ?? []),
			];
		}

		$prompt = "Write one concise, technically accurate description for each subject tag. Use its site, category and parent tags as essential context. Avoid unsupported universal claims and oversimplifications. Do not invent a meaning when context is insufficient; return an empty description for uncertain tags. Do not mention exams, years, question counts or that this is a tag. Use plain text, one complete sentence of at most 25 words and 250 characters.\n"
			. "Return a JSON array with objects containing exactly tag and description. Preserve each tag string exactly.\n"
			. json_encode($promptItems, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
		$payload = [
			'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
			'generationConfig' => [
				'temperature' => 0.1,
				'maxOutputTokens' => 4096,
				'thinkingConfig' => ['thinkingBudget' => 1024],
				'responseMimeType' => 'application/json',
			],
		];
		$url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST => true,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
			CURLOPT_POSTFIELDS => json_encode($payload),
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 45,
		]);
		$response = curl_exec($ch);
		$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = curl_error($ch);
		curl_close($ch);
		if ($error || $httpCode !== 200 || !$response) {
			return ['error' => 'Gemini description batch request failed.'];
		}

		$decoded = json_decode($response, true);
		if (($decoded['candidates'][0]['finishReason'] ?? '') !== 'STOP') {
			return ['error' => 'Gemini did not complete the description batch.'];
		}
		$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
		$descriptions = json_decode($text, true);
		if (!is_array($descriptions)) {
			return ['error' => 'Gemini returned an invalid description batch.'];
		}

		$expectedTags = array_fill_keys(array_column($promptItems, 'tag'), true);
		$results = [];
		foreach ($descriptions as $description) {
			$tag = (string)($description['tag'] ?? '');
			$text = trim(strip_tags((string)($description['description'] ?? '')));
			if ($tag === '' || !isset($expectedTags[$tag]) || $text === '') {
				continue;
			}
			if (qa_strlen($text) > 250) {
				continue;
			}
			$results[$tag] = $text;
		}
		return ['descriptions' => $results];
	}

	public static function gemini_api_key()
	{
		$key = qa_opt('openai_gemini_api_key');
		if (empty($key) && QA_MYSQL_TABLE_PREFIX !== 'qa_') {
			// network sites share the main site's key
			$key = qa_db_read_one_value(qa_db_query_raw("SELECT content FROM qa_options WHERE title='openai_gemini_api_key'"), true);
		}
		return (string)$key;
	}

	public static function get_tag_synonyms()
	{
		$synonyms = '';
                $results = qa_db_read_all_assoc(
                        qa_db_query_sub('SELECT synonym, tag FROM ^tag_synonyms ORDER BY synonym')
                );

                foreach ($results as $row) {
                        $synonyms .= $row['synonym'] . ',' . $row['tag'] . "\n";
		}
		return $synonyms;
	}
	// converts a config string of synonyms to an array [[A,B],[C,D]]
	public static function synonyms_to_array($config)
	{
		$synonyms = [];
		$lines = explode("\n", $config);

		foreach ($lines as $line) {
			$items = explode(',', $line);
			if (!isset($items[1]))
				$items[1] = '';

			// ignore tags being replaced by the same one
			if ($items[0] === $items[1])
				continue;

			$synonyms[] = [
				'from' => trim($items[0]),
				'to' => trim($items[1]),
			];
		}

		return $synonyms;
	}

	// converts each tag to a synonym if it exists
	public static function convert_tags($tags, $synonyms)
	{
		$newtags = [];

		foreach ($tags as $tag) {
			$tag = strtolower($tag);
			foreach ($synonyms as $syn) {
				if ($tag === $syn['from']) {
					$tag = $syn['to'];
					break; // don't need to check more synonyms
				}
			}

			if ($tag != '')
				$newtags[] = $tag;
		}

		return $newtags;
	}
}
