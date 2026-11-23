(function () {
	function clearResults(container) {
		container.replaceChildren();
	}

	function addParentTag(form, tag) {
		var selected = form.querySelector('.qa-tt-parent-selected');
		var existing = Array.from(selected.querySelectorAll('input[name="parent_tags[]"]'))
			.some(function (input) { return input.value === tag; });

		if (existing || tag === form.querySelector('[name="child_tag"]').value) {
			return;
		}

		var chip = document.createElement('span');
		chip.className = 'qa-tt-parent-chip';
		var hidden = document.createElement('input');
		hidden.type = 'hidden';
		hidden.name = 'parent_tags[]';
		hidden.value = tag;
		var label = document.createElement('span');
		label.textContent = tag;
		var remove = document.createElement('button');
		remove.type = 'button';
		remove.dataset.removeParent = '';
		remove.setAttribute('aria-label', 'Remove ' + tag);
		remove.textContent = 'Remove';
		chip.append(hidden, label, remove);
		selected.append(chip);
	}

	function setupSearch(input, parentMode) {
		var container = parentMode ? input.closest('.qa-tt-parent-editor') : input.closest('.qa-tt-tag-search');
		var results = container && container.querySelector('.qa-tt-search-results');
		if (!results) return;

		var timer;
		var requestNumber = 0;
		input.addEventListener('input', function () {
			window.clearTimeout(timer);
			var term = input.value.trim();			
			if (term.length < 2) {
				clearResults(results);
				return;
			}

			timer = window.setTimeout(function () {
				var currentRequest = ++requestNumber;
				var endpoint = input.dataset.endpoint || container.dataset.endpoint;
				var url = new URL(endpoint, window.location.href);
				url.searchParams.set('q', term);
				fetch(url.toString(), { headers: { Accept: 'application/json' } })
					.then(function (response) {
						if (!response.ok) throw new Error('Tag search failed');
						return response.json();
					})
					.then(function (items) {
						if (currentRequest !== requestNumber) return;
						clearResults(results);
						items.forEach(function (item) {
							if (parentMode && (item.word === input.dataset.child || item.type === 'auxiliary')) return;
							var result;
						if (parentMode) {
							result = document.createElement('button');
							result.type = 'button';
							result.addEventListener('click', function () {
								addParentTag(container.querySelector('form'), item.word);
								input.value = '';
								clearResults(results);
							});
						} else {
							result = document.createElement('a');
							result.href = item.url;
						}
						result.className = 'qa-tt-search-result';
						var typeLabel = item.type === 'auxiliary' ? ' · auxiliary'
							: (item.type === 'subject' ? ' · subject/topic' : '');
						result.textContent = item.word + ' (' + item.count + ')' + typeLabel;
						results.append(result);
						});
					})
					.catch(function () { clearResults(results); });
			}, 160);
		});
	}

	function postForm(url, values) {
		var body = new URLSearchParams(values).toString();
		return fetch(url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
			body: body
		}).then(function (response) {
			return response.json().then(function (data) {
				if (!response.ok || data.error) throw new Error(data.error || 'Request failed');
				return data;
			});
		});
	}

	function requestTagSuggestion(button) {
		var panel = button.closest('.qa-tt-ai-suggestion');
		var status = panel.querySelector('.qa-tt-tag-tools-status');
		var descriptionForm = panel.parentElement.querySelector('.qa-tt-description-form');
		var renameForm = panel.parentElement.querySelector('.qa-tt-rename-form');
		button.disabled = true;
		status.textContent = 'Generating suggestion...';
		postForm(panel.dataset.endpoint, { code: panel.dataset.code, tag: panel.dataset.tag })
			.then(function (data) {
				if (data.rename_to) renameForm.querySelector('[name="rename_to"]').value = data.rename_to;
				if (data.description && descriptionForm) descriptionForm.querySelector('[name="description"]').value = data.description;
				status.textContent = descriptionForm
					? 'Review the suggestion, then choose Rename or Save description.'
					: 'Review the name suggestion before renaming.';
			})
			.catch(function (error) { status.textContent = error.message; })
			.finally(function () { button.disabled = false; });
	}

	function startTagRename(button) {
		var form = button.closest('.qa-tt-rename-form');
		var status = form.querySelector('.qa-tt-rename-status');
		var from = form.querySelector('[name="rename_from"]').value;
		var to = form.querySelector('[name="rename_to"]').value.trim();
		if (!to) {
			status.textContent = 'Enter a new tag name first.';
			return;
		}
		if (!window.confirm('Rename "' + from + '" to "' + to + '" across existing questions?')) return;

		button.disabled = true;
		var previousRemaining = Infinity;
		function processBatch() {
			postForm(form.action, {
				action: 'rename-tag',
				code: form.dataset.code,
				rename_from: from,
				rename_to: to
			})
				.then(function (data) {
					if (data.done) {
						status.textContent = 'Rename complete. Opening the new tag...';
						var base = form.dataset.completeBase.replace(/\/?$/, '/');
						window.location.assign(base + encodeURIComponent(data.new_tag));
						return;
					}
					if (data.remaining >= previousRemaining && data.updated === 0) {
						throw new Error('No progress was made. Stop and ask an administrator for help.');
					}
					previousRemaining = data.remaining;
					status.textContent = data.remaining + ' questions remaining...';
					processBatch();
				})
				.catch(function (error) {
					status.textContent = error.message;
					button.disabled = false;
				});
		}
		processBatch();
	}

	function initialize() {
		document.addEventListener('click', function (event) {
			var remove = event.target.closest('[data-remove-parent]');
			if (remove) remove.closest('.qa-tt-parent-chip').remove();
			var suggestButton = event.target.closest('[data-generate-tag-suggestion]');
			if (suggestButton) requestTagSuggestion(suggestButton);
			var renameButton = event.target.closest('[data-start-tag-rename]');
			if (renameButton) startTagRename(renameButton);
		});

		document.querySelectorAll('.qa-tt-tag-search .qa-tt-search-input').forEach(function (input) {
			setupSearch(input, false);
		});
		document.querySelectorAll('.qa-tt-parent-editor .qa-tt-search-input').forEach(function (input) {
			setupSearch(input, true);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initialize);
	} else {
		initialize();
	}
})();