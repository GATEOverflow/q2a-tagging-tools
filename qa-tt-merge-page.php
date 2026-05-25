<?php
/*
    Tagging Tools – Tag Merge Suggestions Page
    Uses Gemini API to detect duplicate/similar tags and suggests merges.
    Admin page at: tag-merge-ai
*/

if (!defined('QA_VERSION')) exit;

require_once 'qa-tt-helper.php';

class qa_tt_merge_page
{
    public function match_request($request)
    {
        return $request === 'tag-merge-ai';
    }

    public function process_request($request)
    {
        $isCron = (qa_get('cron') === 'true');
        if (!$isCron && qa_get_logged_in_level() < QA_USER_LEVEL_ADMIN) {
            header('HTTP/1.0 403 Forbidden');
            echo '<h1>Admin access required</h1>';
            return;
        }

        $this->ensure_table();

        // Handle actions
        if (qa_post_text('action') === 'approve' && qa_post_text('id')) {
            $this->handle_approve((int)qa_post_text('id'));
        } elseif (qa_post_text('action') === 'reject' && qa_post_text('id')) {
            $this->handle_reject((int)qa_post_text('id'));
        } elseif (qa_post_text('action') === 'approve_all') {
            $this->handle_approve_all();
        } elseif (qa_post_text('action') === 'swap' && qa_post_text('id')) {
            $this->handle_swap((int)qa_post_text('id'));
        }

        // Handle scan trigger
        $scanResult = null;
        if (qa_get('scan') !== null) {
            $dryrun = (qa_get('dryrun') !== null);
            $mincount = max(1, (int)(qa_get('mincount') ?: 1));
            $maxcount = (int)(qa_get('maxcount') ?: 0);
            $window = max(5, (int)(qa_get('window') ?: 30));
            $maxpairs = max(1, (int)(qa_get('maxpairs') ?: 50));
            $semantic = (qa_get('semantic') !== null);
            if ($semantic) {
                $scanResult = $this->detect_semantic_duplicates($mincount, $maxcount, $maxpairs, $dryrun);
            } else {
                $scanResult = $this->detect_merge_candidates($mincount, $maxcount, $window, $maxpairs, $dryrun);
            }
        }

        // Handle cron/API mode
        if (qa_get('cron') === 'true' || qa_get('json') !== null) {
            header('Content-Type: application/json');
            if ($scanResult) {
                echo json_encode($scanResult);
            } else {
                echo json_encode(['error' => 'Use ?scan to trigger detection']);
            }
            return;
        }

        return $this->render_page($scanResult);
    }

    private function ensure_table()
    {
        qa_db_query_sub(
            "CREATE TABLE IF NOT EXISTS ^tag_merge_suggestions (
                id INT NOT NULL AUTO_INCREMENT,
                tag_a VARCHAR(120) NOT NULL,
                tag_b VARCHAR(120) NOT NULL,
                category VARCHAR(200) DEFAULT NULL,
                status ENUM('pending','approved','rejected') DEFAULT 'pending',
                created DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY unique_pair (tag_a, tag_b)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    // --- Detection Logic ---

    private function detect_merge_candidates($mincount, $maxcount, $window, $maxpairs, $dryrun)
    {
        set_time_limit(300);

        $apiKey = qa_opt('openai_gemini_api_key');
        if (empty($apiKey)) {
            return ['count' => 0, 'error' => 'Gemini API key not configured (openai_gemini_api_key)'];
        }

        // Fetch all tags with usage count
        $countFilter = "tagcount >= " . (int)$mincount;
        if ($maxcount > 0) $countFilter .= " AND tagcount <= " . (int)$maxcount;

        $tags = qa_db_read_all_assoc(qa_db_query_sub(
            "SELECT word, tagcount FROM ^words WHERE $countFilter ORDER BY word"
        ));

        if (count($tags) < 2) {
            return ['count' => 0, 'tags_scanned' => count($tags), 'error' => 'Not enough tags'];
        }

        // Load existing pairs to skip
        $existingPairs = [];
        $existingRows = qa_db_read_all_assoc(qa_db_query_sub(
            "SELECT tag_a, tag_b FROM ^tag_merge_suggestions"
        ));
        foreach ($existingRows as $er) {
            $existingPairs[$er['tag_a'] . '|' . $er['tag_b']] = true;
            $existingPairs[$er['tag_b'] . '|' . $er['tag_a']] = true;
        }

        // Also load existing synonyms to skip
        $existingSynonyms = [];
        $synRows = qa_db_read_all_assoc(qa_db_query_sub(
            "SELECT synonym, tag FROM ^tag_synonyms"
        ));
        foreach ($synRows as $sr) {
            $existingSynonyms[$sr['synonym'] . '|' . $sr['tag']] = true;
            $existingSynonyms[$sr['tag'] . '|' . $sr['synonym']] = true;
        }

        // Build candidate pairs using sliding window on sorted tags
        $candidates = [];
        $seen = [];
        $n = count($tags);

        // Pre-filter: skip exam/mock/practice/year-specific tags that generate false positives
        $skipTag = [];
        foreach ($tags as $idx => $t) {
            $w = $t['word'];
            if (preg_match('/^(gate|goclasses|go2|go-|tifr|ugc|isi|drdo|isro|nielit|barc|cmi|iitb|iitk|iitd|testsby|qod-|tbb-)/i', $w)
                || preg_match('/[-_]mock[-_]/', $w)
                || preg_match('/[-_](sw|tw|wq)\d/', $w)
                || preg_match('/(19|20)\d{2}/', $w)
                || preg_match('/^ugcnet/', $w)
                || preg_match('/[-_]paper[23]$/', $w)
                || preg_match('/[-_]edition\d/', $w)
                || preg_match('/^\d+-marks$/', $w)
                || preg_match('/^\d+-and-half-marks$/', $w)) {
                $skipTag[$idx] = true;
            }
        }

        for ($i = 0; $i < $n; $i++) {
            if (isset($skipTag[$i])) continue;
            $a = $tags[$i]['word'];
            $aLen = strlen($a);

            for ($j = $i + 1; $j < min($i + $window, $n); $j++) {
                if (isset($skipTag[$j])) continue;
                $b = $tags[$j]['word'];

                // Skip already known pairs
                if (isset($existingPairs[$a . '|' . $b]) || isset($existingSynonyms[$a . '|' . $b])) continue;

                $bLen = strlen($b);
                $maxLen = max($aLen, $bLen);

                // Quick length filter: skip if lengths differ too much
                if (abs($aLen - $bLen) > max(10, $maxLen * 0.4)) continue;

                $lev = levenshtein($a, $b);
                $similarity = 1 - ($lev / $maxLen);
                $isSubstring = false;
                if ($aLen >= 3 && $bLen >= 3) {
                    if (strpos($a, $b) !== false || strpos($b, $a) !== false) {
                        // Avoid matching "mock-1" in "mock-10": if the difference is just trailing digits, skip
                        $shorter = $aLen < $bLen ? $a : $b;
                        $longer = $aLen < $bLen ? $b : $a;
                        $suffix = substr($longer, strlen($shorter));
                        if ($suffix === '' || !preg_match('/^-?\d+$/', $suffix)) {
                            $isSubstring = true;
                        }
                    }
                }
                $pluralMatch = ($a . 's' === $b || $b . 's' === $a || $a . 'es' === $b || $b . 'es' === $a);

                // Also check hyphenated variants: a-b vs ab, a-b vs a-b-c
                $dehypA = str_replace('-', '', $a);
                $dehypB = str_replace('-', '', $b);
                $dehypMatch = ($dehypA === $dehypB);

                if ($similarity >= 0.7 || $isSubstring || $pluralMatch || $dehypMatch) {
                    $key = $a < $b ? $a . '|' . $b : $b . '|' . $a;
                    $seen[$key] = true;
                    $score = $similarity;
                    if ($pluralMatch) $score += 0.3;
                    if ($dehypMatch) $score += 0.3;
                    if ($isSubstring) $score += 0.1;
                    $candidates[] = [
                        'tag_a' => $a,
                        'tag_b' => $b,
                        'count_a' => $tags[$i]['tagcount'],
                        'count_b' => $tags[$j]['tagcount'],
                        '_score' => $score,
                    ];
                }
            }
        }

        // Also do a pass for non-adjacent similar tags using word-part index
        $wordIndex = [];
        foreach ($tags as $idx => $t) {
            if (isset($skipTag[$idx])) continue;
            $parts = explode('-', $t['word']);
            foreach ($parts as $part) {
                if (strlen($part) >= 3) {
                    $wordIndex[$part][] = $idx;
                }
            }
        }

        foreach ($wordIndex as $part => $indices) {
            if (count($indices) < 2 || count($indices) > 50) continue;
            for ($i = 0; $i < count($indices); $i++) {
                for ($j = $i + 1; $j < count($indices); $j++) {
                    $ai = $indices[$i];
                    $bi = $indices[$j];
                    $a = $tags[$ai]['word'];
                    $b = $tags[$bi]['word'];

                    if (isset($existingPairs[$a . '|' . $b]) || isset($existingSynonyms[$a . '|' . $b])) continue;

                    $maxLen = max(strlen($a), strlen($b));
                    $lev = levenshtein($a, $b);
                    $similarity = 1 - ($lev / $maxLen);

                    if ($similarity >= 0.65) {
                        $key2 = $a < $b ? $a . '|' . $b : $b . '|' . $a;
                        if (!isset($seen[$key2])) {
                            $seen[$key2] = true;
                            $candidates[] = [
                                'tag_a' => $a,
                                'tag_b' => $b,
                                'count_a' => $tags[$ai]['tagcount'],
                                'count_b' => $tags[$bi]['tagcount'],
                                '_score' => $similarity,
                            ];
                        }
                    }
                }
            }
        }

        // Pass 3: Normalized form matching (number words ↔ digits, abbreviations)
        $normIndex = [];
        foreach ($tags as $idx => $t) {
            if (isset($skipTag[$idx])) continue;
            $norm = $this->normalize_tag($t['word']);
            if ($norm !== $t['word']) {
                $normIndex[$norm][] = $idx;
            }
        }
        // Also group original tags that match a normalized form
        $tagToIdx = [];
        foreach ($tags as $idx => $t) {
            $tagToIdx[$t['word']] = $idx;
        }
        foreach ($tags as $idx => $t) {
            if (isset($skipTag[$idx])) continue;
            $norm = $t['word']; // original is already a possible normalized form
            if (isset($normIndex[$norm])) {
                $normIndex[$norm][] = $idx;
                $normIndex[$norm] = array_unique($normIndex[$norm]);
            }
        }
        foreach ($normIndex as $norm => $indices) {
            if (count($indices) < 2) continue;
            for ($i = 0; $i < count($indices); $i++) {
                for ($j = $i + 1; $j < count($indices); $j++) {
                    $ai = $indices[$i];
                    $bi = $indices[$j];
                    if ($ai === $bi) continue;
                    $a = $tags[$ai]['word'];
                    $b = $tags[$bi]['word'];
                    if ($a === $b) continue;
                    $key3 = $a < $b ? $a . '|' . $b : $b . '|' . $a;
                    if (isset($seen[$key3])) continue;
                    if (isset($existingPairs[$a . '|' . $b]) || isset($existingSynonyms[$a . '|' . $b])) continue;
                    $seen[$key3] = true;
                    $candidates[] = [
                        'tag_a' => $a,
                        'tag_b' => $b,
                        'count_a' => $tags[$ai]['tagcount'],
                        'count_b' => $tags[$bi]['tagcount'],
                        '_score' => 0.95, // high confidence since normalized forms match
                    ];
                }
            }
        }

        // Deduplicate is done inline via $seen
        // Sort by quality: plural matches and high similarity first
        usort($candidates, function($a, $b) {
            return ($b['_score'] ?? 0) <=> ($a['_score'] ?? 0);
        });
        $uniqueCandidates = $candidates;
        $candidates = array_slice($uniqueCandidates, 0, $maxpairs * 5);

        if (empty($candidates)) {
            return ['count' => 0, 'tags_scanned' => $n, 'candidates_prefilter' => 0];
        }


        // Verify with Gemini in batches
        $confirmed = [];
        $batches = array_chunk($candidates, 15);

        foreach ($batches as $batch) {
            if (count($confirmed) >= $maxpairs) break;

            $pairsForPrompt = [];
            foreach ($batch as $idx => $pair) {
                $pairsForPrompt[] = [
                    'index' => $idx,
                    'tag_a' => $pair['tag_a'] . ' (used ' . $pair['count_a'] . ' times)',
                    'tag_b' => $pair['tag_b'] . ' (used ' . $pair['count_b'] . ' times)',
                ];
            }

            $prompt = "You are a computer science and engineering subject expert. Below are pairs of tags (subtopic names) used on exam questions.\n\n"
                . "For each pair, determine if the two tags refer to the SAME concept and should be merged into one tag.\n"
                . "Rules:\n"
                . "- Merge if they are synonyms, plural/singular variants, abbreviation vs full form, or different phrasings of the same concept.\n"
                . "- Prefer the tag with higher usage count as the primary tag.\n"
                . "- Do NOT merge if they are related but distinct subtopics (e.g., 'stack' vs 'queue', 'bfs' vs 'dfs').\n\n"
                . "Pairs:\n" . json_encode($pairsForPrompt, JSON_PRETTY_PRINT) . "\n\n"
                . "Respond with a JSON array: [{\"index\": 0, \"merge\": true, \"primary\": \"preferred-tag\"}, ...]\n"
                . "If they should NOT be merged, set merge to false and omit primary.\n"
                . "Only return the JSON array, nothing else.";

            $result = $this->call_gemini($apiKey, $prompt);
            if (!is_array($result)) continue;

            foreach ($result as $r) {
                if (count($confirmed) >= $maxpairs) break;
                $idx = $r['index'] ?? null;
                if ($idx === null || !isset($batch[$idx])) continue;
                if (empty($r['merge'])) continue;

                $pair = $batch[$idx];
                $primary = $r['primary'] ?? $pair['tag_b'];
                // Normalize: primary might have count suffix from prompt
                $primary = preg_replace('/\s*\(used \d+ times\)/', '', $primary);

                if ($primary === $pair['tag_a']) {
                    $rename = $pair['tag_b'];
                    $target = $pair['tag_a'];
                } else {
                    $rename = $pair['tag_a'];
                    $target = $primary;
                }

                if (!$dryrun) {
                    qa_db_query_sub(
                        "INSERT IGNORE INTO ^tag_merge_suggestions (tag_a, tag_b, category, created) VALUES ($, $, $, NOW())",
                        $rename, $target, 'all'
                    );
                }
                $confirmed[] = ['tag_a' => $rename, 'tag_b' => $target, 'count_a' => $pair['count_a'], 'count_b' => $pair['count_b']];
            }
        }

        return [
            'count' => count($confirmed),
            'tags_scanned' => $n,
            'candidates_prefilter' => count($uniqueCandidates),
            'pairs' => $confirmed,
            'dryrun' => $dryrun,
        ];
    }

    // --- Semantic Scan: Ask Gemini to find meaning-based duplicates ---

    private function detect_semantic_duplicates($mincount, $maxcount, $maxpairs, $dryrun)
    {
        set_time_limit(600);

        $apiKey = qa_opt('openai_gemini_api_key');
        if (empty($apiKey)) {
            return ['count' => 0, 'error' => 'Gemini API key not configured'];
        }

        // Fetch tags
        $countFilter = "tagcount >= " . (int)$mincount;
        if ($maxcount > 0) $countFilter .= " AND tagcount <= " . (int)$maxcount;

        $tags = qa_db_read_all_assoc(qa_db_query_sub(
            "SELECT word, tagcount FROM ^words WHERE $countFilter ORDER BY tagcount DESC"
        ));
        $n = count($tags);
        if ($n < 2) {
            return ['count' => 0, 'tags_scanned' => $n, 'error' => 'Not enough tags'];
        }

        // Load existing pairs/synonyms to skip
        $existingPairs = [];
        foreach (qa_db_read_all_assoc(qa_db_query_sub("SELECT tag_a, tag_b FROM ^tag_merge_suggestions")) as $er) {
            $existingPairs[$er['tag_a'] . '|' . $er['tag_b']] = true;
            $existingPairs[$er['tag_b'] . '|' . $er['tag_a']] = true;
        }
        foreach (qa_db_read_all_assoc(qa_db_query_sub("SELECT synonym, tag FROM ^tag_synonyms")) as $sr) {
            $existingPairs[$sr['synonym'] . '|' . $sr['tag']] = true;
            $existingPairs[$sr['tag'] . '|' . $sr['synonym']] = true;
        }

        // Filter out exam/mock tags
        $filteredTags = [];
        foreach ($tags as $t) {
            $w = $t['word'];
            if (preg_match('/^(gate|goclasses|go2|go-|tifr|ugc|isi|drdo|isro|nielit|barc|cmi|iitb|iitk|iitd|testsby|qod-|tbb-)/i', $w)
                || preg_match('/[-_]mock[-_]/', $w)
                || preg_match('/[-_](sw|tw|wq)\d/', $w)
                || preg_match('/(19|20)\d{2}/', $w)
                || preg_match('/^ugcnet/', $w)
                || preg_match('/[-_]paper[23]$/', $w)
                || preg_match('/[-_]edition\d/', $w)
                || preg_match('/^\d+-marks$/', $w)
                || preg_match('/^\d+-and-half-marks$/', $w)) {
                continue;
            }
            $filteredTags[] = $w . ' (' . $t['tagcount'] . ')';
        }

        // Send batches to Gemini — 150 tags per batch, max 5 batches to avoid timeout
        $confirmed = [];
        $batchSize = 150;
        $maxBatches = 5;
        $batches = array_chunk($filteredTags, $batchSize);

        $batchesSent = 0;
        foreach ($batches as $batchIdx => $batch) {
            if (count($confirmed) >= $maxpairs || $batchesSent >= $maxBatches) break;
            $batchesSent++;

            $tagList = implode("\n", $batch);

            $prompt = "You are a computer science and engineering subject expert. Below is a list of tags (topic names) used on a Q&A site for exam preparation. The number in parentheses is the usage count.\n\n"
                . "Find ALL pairs of tags that refer to the EXACT SAME concept and should be merged. Look for:\n"
                . "- Abbreviations vs full forms (e.g., 'bst' = 'binary-search-tree', 'dfa' = 'deterministic-finite-automaton')\n"
                . "- Synonyms that mean exactly the same thing (e.g., 'np-hard' = 'np-hardness')\n"
                . "- Typos or misspellings (e.g., 'artifical' = 'artificial', 'bernouli' = 'bernoulli')\n"
                . "- Plural/singular variants (e.g., 'algorithms' = 'algorithm')\n"
                . "- Hyphenated vs non-hyphenated forms of the same word\n\n"
                . "STRICT RULES - Do NOT merge if:\n"
                . "- One tag is a subtopic or subcategory of the other (e.g., 'distance-vector-routing' is NOT 'routing')\n"
                . "- One tag is a specific type within a broader category (e.g., 'continuity' is NOT 'real-analysis')\n"
                . "- They are related but distinct concepts (e.g., 'bfs' vs 'dfs', 'stack' vs 'queue', 'tcp' vs 'udp')\n"
                . "- One tag is a combined subject name (e.g., 'set-theory&algebra' is NOT 'set-theory')\n"
                . "- Only merge when a human would consider BOTH tags to be 100% interchangeable names for the same concept.\n\n"
                . "Tags:\n" . $tagList . "\n\n"
                . "Respond with a JSON array of merge pairs: [{\"tag_a\": \"less-used-tag\", \"tag_b\": \"preferred-tag\", \"reason\": \"brief reason\"}]\n"
                . "The preferred tag (tag_b) should be the one with higher usage count.\n"
                . "If no duplicates found, return an empty array [].\n"
                . "Only return the JSON array, nothing else.";

            $result = $this->call_gemini($apiKey, $prompt, 8000);
            if (!is_array($result)) continue;

            foreach ($result as $r) {
                if (count($confirmed) >= $maxpairs) break;
                $tagA = trim($r['tag_a'] ?? '');
                $tagB = trim($r['tag_b'] ?? '');
                if (empty($tagA) || empty($tagB) || $tagA === $tagB) continue;

                // Strip any usage count that Gemini might include
                $tagA = preg_replace('/\s*\(\d+\)\s*$/', '', $tagA);
                $tagB = preg_replace('/\s*\(\d+\)\s*$/', '', $tagB);

                // Skip already known pairs
                if (isset($existingPairs[$tagA . '|' . $tagB])) continue;

                // Verify both tags actually exist
                $aExists = qa_db_read_one_value(qa_db_query_sub("SELECT COUNT(*) FROM ^words WHERE word=$", $tagA), true);
                $bExists = qa_db_read_one_value(qa_db_query_sub("SELECT COUNT(*) FROM ^words WHERE word=$", $tagB), true);
                if (!$aExists || !$bExists) continue;

                if (!$dryrun) {
                    qa_db_query_sub(
                        "INSERT IGNORE INTO ^tag_merge_suggestions (tag_a, tag_b, category, created) VALUES ($, $, $, NOW())",
                        $tagA, $tagB, 'semantic'
                    );
                }
                $confirmed[] = [
                    'tag_a' => $tagA,
                    'tag_b' => $tagB,
                    'reason' => $r['reason'] ?? '',
                ];
                $existingPairs[$tagA . '|' . $tagB] = true;
                $existingPairs[$tagB . '|' . $tagA] = true;
            }
        }

        return [
            'count' => count($confirmed),
            'tags_scanned' => count($filteredTags),
            'batches_sent' => $batchesSent,
            'pairs' => $confirmed,
            'dryrun' => $dryrun,
            'mode' => 'semantic',
        ];
    }

    private function call_gemini($apiKey, $prompt, $maxTokens = 4000)
    {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);
        $data = [
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'temperature' => 0.1,
                'maxOutputTokens' => $maxTokens,
            ],
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || empty($response)) return null;

        $decoded = json_decode($response, true);
        $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
        // Strip markdown code block wrapper if present
        $text = preg_replace('/^```json\s*/', '', trim($text));
        $text = preg_replace('/\s*```$/', '', $text);
        return json_decode($text, true);
    }

    private function normalize_tag($tag)
    {
        // Number words → digits
        $numberMap = [
            'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3',
            'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7',
            'eight' => '8', 'nine' => '9', 'ten' => '10',
            'first' => '1st', 'second' => '2nd', 'third' => '3rd',
        ];

        // Common abbreviation expansions (long → short)
        $abbrMap = [
            'dimensions' => 'd', 'dimensional' => 'd', 'dimension' => 'd',
            'number' => 'num', 'numbers' => 'nums',
            'address' => 'addr', 'addresses' => 'addrs',
            'algorithm' => 'algo', 'algorithms' => 'algos',
            'application' => 'app', 'applications' => 'apps',
            'expression' => 'expr', 'expressions' => 'exprs',
            'function' => 'func', 'functions' => 'funcs',
            'generation' => 'gen',
            'maximum' => 'max', 'minimum' => 'min',
            'optimization' => 'opt',
            'representation' => 'repr', 'representations' => 'reprs',
        ];

        $parts = explode('-', $tag);
        $normalized = [];
        foreach ($parts as $part) {
            if (isset($numberMap[$part])) {
                $normalized[] = $numberMap[$part];
            } elseif (isset($abbrMap[$part])) {
                $normalized[] = $abbrMap[$part];
            } else {
                $normalized[] = $part;
            }
        }

        // Collapse adjacent digit+single-letter pairs: "3-d" → "3d"
        $collapsed = [];
        for ($i = 0; $i < count($normalized); $i++) {
            if ($i + 1 < count($normalized)
                && preg_match('/^\d+$/', $normalized[$i])
                && preg_match('/^[a-z]$/', $normalized[$i + 1])) {
                $collapsed[] = $normalized[$i] . $normalized[$i + 1];
                $i++; // skip next
            } else {
                $collapsed[] = $normalized[$i];
            }
        }

        // Remove filler words
        $fillers = ['in', 'of', 'the', 'a', 'an', 'for', 'and', 'with', 'by', 'to', 'on'];
        $collapsed = array_values(array_filter($collapsed, function($p) use ($fillers) {
            return !in_array($p, $fillers);
        }));

        return implode('-', $collapsed);
    }

    // --- Action Handlers ---

    private function handle_approve($id)
    {
        $row = qa_db_read_one_assoc(qa_db_query_sub(
            "SELECT tag_a, tag_b FROM ^tag_merge_suggestions WHERE id=# AND status='pending'", $id
        ), true);
        if (!$row) return;

        // Add to tag_synonyms (tag_a is renamed TO tag_b)
        qa_db_query_sub(
            "INSERT INTO ^tag_synonyms (synonym, tag) VALUES ($, $) ON DUPLICATE KEY UPDATE tag=$",
            $row['tag_a'], $row['tag_b'], $row['tag_b']
        );

        // Update exam tag column
        qa_db_query_sub("UPDATE ^exams SET tag=$ WHERE tag=$", $row['tag_b'], $row['tag_a']);

        qa_db_query_sub("UPDATE ^tag_merge_suggestions SET status='approved' WHERE id=#", $id);
    }

    private function handle_reject($id)
    {
        qa_db_query_sub("UPDATE ^tag_merge_suggestions SET status='rejected' WHERE id=#", $id);
    }

    private function handle_swap($id)
    {
        qa_db_query_sub(
            "UPDATE ^tag_merge_suggestions SET tag_a=(@tmp:=tag_a), tag_a=tag_b, tag_b=@tmp WHERE id=#",
            $id
        );
    }

    private function handle_approve_all()
    {
        $rows = qa_db_read_all_assoc(qa_db_query_sub(
            "SELECT id, tag_a, tag_b FROM ^tag_merge_suggestions WHERE status='pending'"
        ));
        foreach ($rows as $row) {
            qa_db_query_sub(
                "INSERT INTO ^tag_synonyms (synonym, tag) VALUES ($, $) ON DUPLICATE KEY UPDATE tag=$",
                $row['tag_a'], $row['tag_b'], $row['tag_b']
            );
            qa_db_query_sub("UPDATE ^exams SET tag=$ WHERE tag=$", $row['tag_b'], $row['tag_a']);
            qa_db_query_sub("UPDATE ^tag_merge_suggestions SET status='approved' WHERE id=#", $row['id']);
        }
    }

    // --- Render Page ---

    private function render_page($scanResult)
    {
        $qa_content = qa_content_prepare();
        $qa_content['title'] = 'Tag Merge Suggestions';

        // Count stats
        $stats = qa_db_read_one_assoc(qa_db_query_sub(
            "SELECT
                SUM(status='pending') as pending,
                SUM(status='approved') as approved,
                SUM(status='rejected') as rejected,
                COUNT(*) as total
             FROM ^tag_merge_suggestions"
        ), true);

        $pending = (int)($stats['pending'] ?? 0);
        $approved = (int)($stats['approved'] ?? 0);
        $rejected = (int)($stats['rejected'] ?? 0);

        // Pagination
        $page = max(1, (int)(qa_get('page') ?: 1));
        $perPage = max(10, (int)(qa_get('per_page') ?: 50));
        $statusFilter = qa_get('status') ?: 'pending';
        $offset = ($page - 1) * $perPage;

        $rows = qa_db_read_all_assoc(qa_db_query_sub(
            "SELECT ms.*, w1.tagcount AS count_a, w2.tagcount AS count_b
             FROM ^tag_merge_suggestions ms
             LEFT JOIN ^words w1 ON w1.word = ms.tag_a
             LEFT JOIN ^words w2 ON w2.word = ms.tag_b
             WHERE ms.status=$
             ORDER BY ms.created DESC
             LIMIT #,#",
            $statusFilter, $offset, $perPage
        ));

        $totalFiltered = $statusFilter === 'pending' ? $pending : ($statusFilter === 'approved' ? $approved : $rejected);
        $totalPages = max(1, ceil($totalFiltered / $perPage));

        ob_start();
        ?>
        <style>
            .tt-merge-wrap { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; max-width: 1100px; }
            .tt-stats { display: flex; gap: 16px; margin-bottom: 16px; }
            .tt-stat { padding: 8px 16px; border-radius: 6px; font-size: 14px; font-weight: 600; }
            .tt-stat-pending { background: #fff3cd; color: #856404; }
            .tt-stat-approved { background: #d4edda; color: #155724; }
            .tt-stat-rejected { background: #f8d7da; color: #721c24; }
            .tt-tabs { display: flex; gap: 4px; margin-bottom: 16px; }
            .tt-tab { padding: 6px 16px; border-radius: 6px 6px 0 0; text-decoration: none; font-size: 13px; font-weight: 600; border: 1px solid #ddd; border-bottom: none; color: #555; background: #f8f8f8; }
            .tt-tab.active { background: #fff; color: #333; border-bottom: 1px solid #fff; margin-bottom: -1px; position: relative; z-index: 1; }
            .tt-table { width: 100%; border-collapse: collapse; border: 1px solid #ddd; font-size: 13px; background: #fff; }
            .tt-table th { background: #f5f5f5; padding: 8px 10px; text-align: left; border-bottom: 2px solid #ddd; font-size: 12px; text-transform: uppercase; color: #666; }
            .tt-table td { padding: 7px 10px; border-bottom: 1px solid #eee; }
            .tt-table tr:hover { background: #fafafa; }
            .tt-tag { display: inline-block; padding: 2px 8px; border-radius: 3px; font-size: 12px; font-family: monospace; text-decoration: none; }
            .tt-tag:hover { text-decoration: underline; }
            .tt-tag-from { background: #ffeeba; color: #856404; }
            .tt-tag-to { background: #c3e6cb; color: #155724; }
            .tt-count { font-size: 11px; color: #888; }
            .tt-btn { display: inline-block; padding: 4px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 12px; font-weight: 600; text-decoration: none; }
            .tt-btn-approve { background: #28a745; color: #fff; }
            .tt-btn-approve:hover { background: #218838; }
            .tt-btn-reject { background: #dc3545; color: #fff; }
            .tt-btn-reject:hover { background: #c82333; }
            .tt-btn-swap { background: #6f42c1; color: #fff; }
            .tt-btn-swap:hover { background: #5a32a3; }
            .tt-btn-scan { background: #007bff; color: #fff; padding: 8px 20px; font-size: 14px; }
            .tt-btn-scan:hover { background: #0069d9; }
            .tt-btn-all { background: #17a2b8; color: #fff; padding: 6px 16px; }
            .tt-btn-all:hover { background: #138496; }
            .tt-scan-box { background: #f0f4ff; border: 1px solid #b8daff; border-radius: 8px; padding: 16px; margin-bottom: 20px; }
            .tt-scan-params { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-top: 10px; }
            .tt-scan-params label { font-size: 13px; font-weight: 600; }
            .tt-scan-params input { width: 70px; padding: 4px 8px; border: 1px solid #ccc; border-radius: 4px; font-size: 13px; }
            .tt-result { margin: 12px 0; padding: 10px 14px; border-radius: 6px; font-size: 13px; }
            .tt-result-ok { background: #d4edda; border: 1px solid #c3e6cb; color: #155724; }
            .tt-result-warn { background: #fff3cd; border: 1px solid #ffeeba; color: #856404; }
            .tt-pager { margin-top: 12px; display: flex; gap: 4px; }
            .tt-pager a, .tt-pager span { padding: 4px 10px; border: 1px solid #ddd; border-radius: 4px; font-size: 12px; text-decoration: none; color: #333; }
            .tt-pager span.current { background: #007bff; color: #fff; border-color: #007bff; }
            .tt-arrow { font-size: 16px; vertical-align: middle; }
            .tt-info { margin-top:20px; padding:12px; background:#f8f9fa; border-radius:6px; font-size:12px; color:#666; }

            /* Dark mode — Polaris theme uses [data-theme="dark"] */
            [data-theme="dark"] .tt-merge-wrap { color: #e0e0e0; }
            [data-theme="dark"] .tt-table { background: #1e1e1e; border-color: #444; }
            [data-theme="dark"] .tt-table th { background: #2d2d2d; color: #aaa; border-color: #444; }
            [data-theme="dark"] .tt-table td { border-color: #333; color: #ddd; }
            [data-theme="dark"] .tt-table tr:hover { background: #252525; }
            [data-theme="dark"] .tt-tag-from { background: #5c4a1e; color: #ffd96a; }
            [data-theme="dark"] .tt-tag-to { background: #1e4a2e; color: #7ddf9a; }
            [data-theme="dark"] .tt-count { color: #999; }
            [data-theme="dark"] .tt-arrow { color: #aaa; }
            [data-theme="dark"] .tt-tab { background: #2d2d2d; color: #aaa; border-color: #444; }
            [data-theme="dark"] .tt-tab.active { background: #1e1e1e; color: #eee; border-bottom-color: #1e1e1e; }
            [data-theme="dark"] .tt-stat-pending { background: #5c4a1e; color: #ffd96a; }
            [data-theme="dark"] .tt-stat-approved { background: #1e4a2e; color: #7ddf9a; }
            [data-theme="dark"] .tt-stat-rejected { background: #4a1e1e; color: #ff8a8a; }
            [data-theme="dark"] .tt-scan-box { background: #1a2332; border-color: #2a4a6b; color: #ccc; }
            [data-theme="dark"] .tt-scan-box p { color: #aaa !important; }
            [data-theme="dark"] .tt-scan-params label { color: #ccc; }
            [data-theme="dark"] .tt-scan-params input { background: #2d2d2d; border-color: #555; color: #ddd; }
            [data-theme="dark"] .tt-result-ok { background: #1e4a2e; border-color: #2a6a3e; color: #7ddf9a; }
            [data-theme="dark"] .tt-result-warn { background: #5c4a1e; border-color: #7a6a2e; color: #ffd96a; }
            [data-theme="dark"] .tt-pager a, [data-theme="dark"] .tt-pager span { border-color: #444; color: #ccc; background: #2d2d2d; }
            [data-theme="dark"] .tt-pager span.current { background: #0069d9; color: #fff; border-color: #0069d9; }
            [data-theme="dark"] .tt-info { background: #2d2d2d; color: #aaa; }
            [data-theme="dark"] .tt-info a { color: #6db3f2; }
        </style>

        <div class="tt-merge-wrap">

        <!-- Stats -->
        <div class="tt-stats">
            <span class="tt-stat tt-stat-pending">Pending: <?= $pending ?></span>
            <span class="tt-stat tt-stat-approved">Approved: <?= $approved ?></span>
            <span class="tt-stat tt-stat-rejected">Rejected: <?= $rejected ?></span>
        </div>

        <!-- Scan Box -->
        <div class="tt-scan-box">
            <strong>Scan for Duplicate Tags</strong>
            <p style="font-size:13px; margin:6px 0 0; color:#555;">
                <strong>String Scan:</strong> Finds duplicates via text similarity (Levenshtein, substrings, plurals, normalization) then verifies with Gemini.<br>
                <strong>Semantic Scan:</strong> Sends tags directly to Gemini to find meaning-based duplicates (abbreviations, synonyms, typos) that string matching misses.
            </p>
            <form method="get" action="<?= qa_path('tag-merge-ai') ?>">
                <input type="hidden" name="qa" value="tag-merge-ai">
                <input type="hidden" name="scan" value="1">
                <div class="tt-scan-params">
                    <label>Min count: <input type="number" name="mincount" value="1" min="1"></label>
                    <label>Max count: <input type="number" name="maxcount" value="0" min="0" title="0 = no limit"></label>
                    <label>Window: <input type="number" name="window" value="30" min="5" max="100"></label>
                    <label>Max pairs: <input type="number" name="maxpairs" value="50" min="1" max="200"></label>
                    <button type="submit" class="tt-btn tt-btn-scan">String Scan</button>
                    <button type="submit" name="semantic" value="1" class="tt-btn" style="background:#6f42c1;color:#fff;">Semantic Scan</button>
                    <button type="submit" name="dryrun" value="1" class="tt-btn" style="background:#6c757d;color:#fff;">Dry Run</button>
                </div>
            </form>
        </div>

        <?php if ($scanResult): ?>
            <div class="tt-result <?= ($scanResult['count'] ?? 0) > 0 ? 'tt-result-ok' : 'tt-result-warn' ?>">
                <?php if (isset($scanResult['error'])): ?>
                    Error: <?= qa_html($scanResult['error']) ?>
                <?php elseif (($scanResult['mode'] ?? '') === 'semantic'): ?>
                    <strong>[Semantic]</strong>
                    Scanned <?= $scanResult['tags_scanned'] ?? '?' ?> tags
                    in <?= $scanResult['batches_sent'] ?? '?' ?> batches
                    &rarr; <strong><?= $scanResult['count'] ?> merge suggestions</strong>
                    <?= !empty($scanResult['dryrun']) ? ' (dry run — not saved)' : ' saved' ?>
                <?php else: ?>
                    <strong>[String]</strong>
                    Scanned <?= $scanResult['tags_scanned'] ?? '?' ?> tags
                    &rarr; <?= $scanResult['candidates_prefilter'] ?? '?' ?> pre-filter candidates
                    &rarr; <strong><?= $scanResult['count'] ?> merge suggestions</strong>
                    <?= !empty($scanResult['dryrun']) ? ' (dry run — not saved)' : ' saved' ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Tabs -->
        <div class="tt-tabs">
            <?php foreach (['pending', 'approved', 'rejected'] as $s): ?>
                <a href="<?= qa_path('tag-merge-ai', ['status' => $s]) ?>"
                   class="tt-tab <?= $statusFilter === $s ? 'active' : '' ?>">
                    <?= ucfirst($s) ?>
                    (<?= $s === 'pending' ? $pending : ($s === 'approved' ? $approved : $rejected) ?>)
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Bulk actions for pending -->
        <?php if ($statusFilter === 'pending' && $pending > 0): ?>
            <div style="margin-bottom: 10px;">
                <form method="post" style="display:inline;" onsubmit="return confirm('Approve ALL <?= $pending ?> pending suggestions and add them as synonyms?');">
                    <input type="hidden" name="action" value="approve_all">
                    <button type="submit" class="tt-btn tt-btn-all">Approve All Pending (<?= $pending ?>)</button>
                </form>
            </div>
        <?php endif; ?>

        <!-- Table -->
        <table class="tt-table">
            <thead>
                <tr>
                    <th>Rename (from)</th>
                    <th></th>
                    <th>To (primary)</th>
                    <th>Created</th>
                    <?php if ($statusFilter === 'pending'): ?><th>Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($rows)): ?>
                <tr><td colspan="5" style="text-align:center; padding:20px; color:#888;">No <?= qa_html($statusFilter) ?> suggestions.</td></tr>
            <?php else: ?>
                <?php foreach ($rows as $row): ?>
                <tr>
                    <td>
                        <a href="<?= qa_path('tag/' . qa_html($row['tag_a'])) ?>" class="tt-tag tt-tag-from" target="_blank"><?= qa_html($row['tag_a']) ?></a>
                        <span class="tt-count">(<?= (int)$row['count_a'] ?>)</span>
                    </td>
                    <td><span class="tt-arrow">&rarr;</span></td>
                    <td>
                        <a href="<?= qa_path('tag/' . qa_html($row['tag_b'])) ?>" class="tt-tag tt-tag-to" target="_blank"><?= qa_html($row['tag_b']) ?></a>
                        <span class="tt-count">(<?= (int)$row['count_b'] ?>)</span>
                    </td>
                    <td style="font-size:12px; color:#888;"><?= qa_html($row['created']) ?></td>
                    <?php if ($statusFilter === 'pending'): ?>
                    <td style="white-space:nowrap;">
                        <form method="post" style="display:inline;">
                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                            <button type="submit" name="action" value="approve" class="tt-btn tt-btn-approve" title="Add as synonym and rename">✓</button>
                            <button type="submit" name="action" value="swap" class="tt-btn tt-btn-swap" title="Swap from/to">⇄</button>
                            <button type="submit" name="action" value="reject" class="tt-btn tt-btn-reject" title="Reject">✗</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
        <div class="tt-pager">
            <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                <?php if ($p == $page): ?>
                    <span class="current"><?= $p ?></span>
                <?php else: ?>
                    <a href="<?= qa_path('tag-merge-ai', ['status' => $statusFilter, 'page' => $p, 'per_page' => $perPage]) ?>"><?= $p ?></a>
                <?php endif; ?>
            <?php endfor; ?>
        </div>
        <?php endif; ?>

        <!-- Info -->
        <div class="tt-info">
            <strong>How it works:</strong><br>
            1. <strong>Scan</strong> compares tags using string similarity + Gemini AI verification.<br>
            2. <strong>Approve</strong> adds the pair to the Tag Synonyms table (tag_a → tag_b).<br>
            3. Go to <a href="<?= qa_path('admin/plugins') ?>">Admin → Plugins → Tagging Tools</a> and click <em>Rename tags now</em> to apply all approved synonyms to existing questions.<br>
            <br>
            <strong>Params:</strong> min/max count = tag usage range to scan. Window = how many adjacent sorted tags to compare (higher = slower but finds more). Max pairs = max suggestions per scan.
        </div>

        </div>
        <?php
        $qa_content['custom'] = ob_get_clean();

        return $qa_content;
    }
}
