/* Beezy Backup admin — no dependencies. */
(function () {
	'use strict';
	if (typeof window.BeezyBackupAdmin === 'undefined') { return; }
	var B = window.BeezyBackupAdmin, t = B.i18n;

	function $(sel, ctx) { return (ctx || document).querySelector(sel); }
	function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }

	function ajax(action, data, opts) {
		var fd = data instanceof FormData ? data : new FormData();
		if (!(data instanceof FormData)) {
			Object.keys(data || {}).forEach(function (k) {
				var v = data[k];
				if (Array.isArray(v)) { v.forEach(function (x) { fd.append(k + '[]', x); }); }
				else if (v && typeof v === 'object') { Object.keys(v).forEach(function (s) { fd.append(k + '[' + s + ']', v[s]); }); }
				else { fd.append(k, v); }
			});
		}
		fd.append('action', 'beezy_backup_' + action);
		if (!(opts && opts.nopriv)) { fd.append('_ajax_nonce', B.nonce); }
		return fetch(B.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json().catch(function () { throw new Error('HTTP ' + r.status); }); })
			.then(function (j) {
				if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || t.error); }
				return j.data;
			});
	}

	function notice(msg, type) {
		var n = document.createElement('div');
		n.className = 'notice notice-' + (type || 'success') + ' is-dismissible bzb-js-notice';
		n.innerHTML = '<p></p>';
		n.firstChild.textContent = msg;
		var wrap = $('.bzb-wrap .nav-tab-wrapper');
		wrap.parentNode.insertBefore(n, wrap);
		window.scrollTo({ top: 0, behavior: 'smooth' });
	}

	/* ---------------- Progress / job polling ---------------- */

	var poll = null;
	function track(job, onDone) {
		var box = $('#bzb-progress');
		if (!box) { return; }
		box.hidden = false;
		box.classList.remove('bzb-ok', 'bzb-bad');
		$('#bzb-cancel').hidden = false;
		$('#bzb-progress-title').textContent = job.type === 'restore' ? 'Restore' : (job.type === 'fetch' ? t.preparing : 'Backup');
		$('#bzb-cancel').onclick = function () {
			if (!confirm(t.confirmCancel)) { return; }
			ajax('cancel', { nonce: job.nonce }).catch(function () {});
		};
		clearTimeout(poll);
		(function tick() {
			var req = job.key
				? ajax('job_status', { nonce: job.nonce, key: job.key }, { nopriv: true })
				: ajax('status', { nonce: job.nonce });
			req.then(function (s) {
				if (s.status === 'none') { box.hidden = true; return; }
				$('#bzb-bar-fill').style.width = (s.overall || 0) + '%';
				$('#bzb-progress-msg').textContent = (s.message || '') + (s.status !== 'running' ? ' — ' + (t[s.status] || s.status) : '');
				$('#bzb-progress-log').textContent = s.log || '';
				if (s.status === 'running') { poll = setTimeout(tick, 2500); return; }
				box.classList.add(s.status === 'complete' ? 'bzb-ok' : 'bzb-bad');
				$('#bzb-cancel').hidden = true;
				if (onDone) { onDone(s); }
			}).catch(function () { poll = setTimeout(tick, 5000); });
		})();
	}

	if (B.active && $('#bzb-progress')) {
		track({ nonce: B.active.nonce, type: B.active.type }, function () { setTimeout(function () { location.reload(); }, 1500); });
	}

	/* ---------------- Backup now ---------------- */

	var dlgBackup = $('#bzb-dlg-backup');
	if ($('#bzb-backup-now') && dlgBackup) {
		$('#bzb-backup-now').addEventListener('click', function () { dlgBackup.showModal(); });
		dlgBackup.addEventListener('close', function () {
			if (dlgBackup.returnValue !== 'ok') { return; }
			var f = dlgBackup.querySelector('form');
			var ents = $$('input[name=entities]:checked', f).map(function (i) { return i.value; });
			var db = f.db.checked, files = f.files.checked && ents.length > 0;
			if (!db && !files) { alert(t.selectSomething); return; }
			ajax('backup_now', { db: db ? 1 : 0, files: files ? 1 : 0, entities: ents, remote: f.remote && f.remote.checked ? 1 : 0 })
				.then(function (job) { track(job, function () { setTimeout(function () { location.reload(); }, 1500); }); })
				.catch(function (e) { notice(e.message, 'error'); });
		});
	}

	/* ---------------- Table actions ---------------- */

	var dlgRestore = $('#bzb-dlg-restore');
	var restoreSet = null;

	document.addEventListener('click', function (e) {
		var el = e.target.closest('button, a');
		if (!el) { return; }
		var row = el.closest('tr[data-set]');

		if (el.hasAttribute('data-bzb-restore') && row) {
			restoreSet = row.getAttribute('data-set');
			var ents = JSON.parse(row.getAttribute('data-entities') || '[]');
			$$('#bzb-restore-list li').forEach(function (li) {
				var has = ents.indexOf(li.getAttribute('data-entity')) !== -1;
				li.hidden = !has;
				li.querySelector('input').checked = has;
			});
			dlgRestore.showModal();
		}

		if (el.hasAttribute('data-bzb-delete') && row) {
			if (!confirm(t.confirmDelete)) { return; }
			el.disabled = true;
			ajax('delete_set', { set: row.getAttribute('data-set') })
				.then(function () { row.remove(); })
				.catch(function (err) { el.disabled = false; notice(err.message, 'error'); });
		}

		if (el.hasAttribute('data-bzb-log')) {
			var dlg = $('#bzb-dlg-log');
			$('#bzb-log-body').textContent = '…';
			dlg.showModal();
			ajax('log', { nonce: el.getAttribute('data-bzb-log') })
				.then(function (d) { $('#bzb-log-body').textContent = d.log; })
				.catch(function (err) { $('#bzb-log-body').textContent = err.message; });
		}

		if (el.hasAttribute('data-bzb-download')) {
			var name = el.getAttribute('data-bzb-download');
			el.classList.add('is-busy');
			var go = function () {
				return ajax('download_prepare', { name: name }).then(function (d) {
					if (d.url) { el.classList.remove('is-busy'); window.location = d.url; return; }
					track(d, function (s) { if (s.status === 'complete') { go(); } else { el.classList.remove('is-busy'); } });
				});
			};
			go().catch(function (err) { el.classList.remove('is-busy'); notice(err.message, 'error'); });
		}

		if (el.hasAttribute('data-bzb-rescan')) {
			el.disabled = true;
			ajax('rescan', { remote: el.getAttribute('data-bzb-rescan') })
				.then(function () { location.reload(); })
				.catch(function (err) { el.disabled = false; notice(err.message, 'error'); });
		}

		if (el.hasAttribute('data-bzb-test')) {
			var id = el.getAttribute('data-bzb-test');
			var box = el.closest('.bzb-provider-settings');
			var out = box.querySelector('.bzb-test-result');
			var fields = {};
			$$('[name^="beezy_backup_storage[' + id + ']"]', box).forEach(function (i) {
				var k = i.name.replace(/^beezy_backup_storage\[[^\]]+\]\[([^\]]+)\]$/, '$1');
				if (i.type === 'checkbox') { if (i.checked) { fields[k] = '1'; } }
				else if (!(i.type === 'hidden' && fields[k] !== undefined)) { fields[k] = i.value; }
			});
			out.className = 'bzb-test-result';
			out.textContent = '…';
			el.disabled = true;
			ajax('test_storage', { provider: id, fields: fields })
				.then(function (d) { out.classList.add('ok'); out.textContent = d.message; })
				.catch(function (err) { out.classList.add('bad'); out.textContent = err.message; })
				.then(function () { el.disabled = false; });
		}

		if (el.hasAttribute('data-bzb-disconnect')) {
			ajax('disconnect', { provider: el.getAttribute('data-bzb-disconnect') }).then(function () { location.reload(); });
		}
	});

	if (dlgRestore) {
		dlgRestore.addEventListener('close', function () {
			if (dlgRestore.returnValue !== 'ok' || !restoreSet) { return; }
			var ents = $$('#bzb-restore-list li:not([hidden]) input:checked').map(function (i) { return i.value; });
			if (!ents.length) { alert(t.selectSomething); return; }
			ajax('restore', { set: restoreSet, entities: ents })
				.then(function (job) {
					track(job, function (s) {
						if (s.status === 'complete') { notice(t.restoreDone); } else { notice((s.errors || []).join(' ') || t.failed, 'error'); }
					});
				})
				.catch(function (err) { notice(err.message, 'error'); });
		});
	}

	/* ---------------- Upload archives ---------------- */

	var zone = $('#bzb-upload');
	if (zone) {
		$('#bzb-upload-btn').addEventListener('click', function () { zone.hidden = !zone.hidden; });
		var input = $('#bzb-upload-input');
		input.addEventListener('change', function () { uploadAll(Array.prototype.slice.call(input.files)); });
		['dragenter', 'dragover'].forEach(function (ev) { zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-over'); }); });
		['dragleave', 'drop'].forEach(function (ev) { zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-over'); }); });
		zone.addEventListener('drop', function (e) { uploadAll(Array.prototype.slice.call(e.dataTransfer.files)); });
	}

	var NAME_RE = /^backup_\d{4}-\d{2}-\d{2}-\d{4}_.*_[a-z0-9]{12}-(db\.gz(\.crypt)?|[a-z]{2,20}\d*\.zip)$/;

	function uploadAll(files) {
		var status = $('#bzb-upload-status');
		var queue = files.filter(function (f) {
			if (NAME_RE.test(f.name)) { return true; }
			notice(t.badFile + ' ' + f.name, 'error');
			return false;
		});
		(function next() {
			var f = queue.shift();
			if (!f) { if (files.length) { notice(t.uploadDone); setTimeout(function () { location.reload(); }, 1200); } return; }
			var line = document.createElement('div');
			status.appendChild(line);
			uploadFile(f, line).then(next).catch(function (e) { line.textContent = f.name + ': ' + e.message; next(); });
		})();
	}

	function uploadFile(file, line) {
		var size = parseInt(B.chunk, 10) > 0 ? parseInt(B.chunk, 10) : 1048576, offset = 0;
		return new Promise(function (resolve, reject) {
			(function send() {
				var fd = new FormData();
				fd.append('name', file.name);
				fd.append('offset', offset);
				fd.append('total', file.size);
				fd.append('chunk', file.slice(offset, offset + size), 'chunk');
				ajax('upload_chunk', fd).then(function (d) {
					offset = d.done ? file.size : parseInt(d.offset, 10);
					line.textContent = t.uploading + ' ' + file.name + ': ' + Math.floor(offset / Math.max(1, file.size) * 100) + '%';
					if (d.done) { resolve(); } else { send(); }
				}).catch(reject);
			})();
		});
	}

	/* ---------------- Settings: show selected providers ---------------- */

	var form = $('#bzb-settings-form');
	if (form) {
		var sync = function () {
			var chosen = $$('input[name="bzb[remotes][]"]:checked', form).map(function (i) { return i.value; });
			$$('.bzb-provider-settings', form).forEach(function (box) {
				box.hidden = chosen.indexOf(box.getAttribute('data-provider')) === -1;
			});
			$$('.bzb-provider', form).forEach(function (l) {
				var i = l.querySelector('input');
				l.classList.toggle('is-checked', !!(i && i.checked));
			});
		};
		form.addEventListener('change', sync);
		sync();
		$$('.bzb-copy').forEach(function (c) {
			c.title = 'Click to copy';
			c.addEventListener('click', function () { if (navigator.clipboard) { navigator.clipboard.writeText(c.textContent); } });
		});
	}
})();
