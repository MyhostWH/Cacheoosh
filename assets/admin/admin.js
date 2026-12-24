/* Cacheoosh admin: tiny, no dependencies. Every control is a real form field; this file only adds motion and shortcuts. */
(() => {
	const cfg = window.cacheoosh;
	const root = document.querySelector('.mc');
	if (!cfg || !root) return;
	const $ = (s, r = root) => r.querySelector(s);
	const $$ = (s, r = root) => [...r.querySelectorAll(s)];
	const toast = $('.mc-toast');
	const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
	let timer;
	root.classList.add('mc-js');

	const show = (messages, ok) => {
		toast.textContent = (messages || []).join(' ');
		toast.classList.toggle('is-bad', !ok);
		toast.classList.toggle('is-show', !!toast.textContent);
		clearTimeout(timer);
		timer = setTimeout(() => toast.classList.remove('is-show'), ok ? 5000 : 10000);
	};

	const call = async (path, body, method = 'POST') => {
		root.setAttribute('aria-busy', 'true');
		try {
			const res = await fetch(cfg.root + path, {
				method,
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: method === 'GET' ? undefined : JSON.stringify(body || {}),
			});
			const data = await res.json();
			const ok = res.ok && data.ok !== false;
			if (data.messages || data.message || !ok) show(data.messages || [data.message || cfg.error], ok);
			return ok ? data : null;
		} catch (e) {
			show([cfg.error], false);
			return null;
		} finally {
			root.removeAttribute('aria-busy');
		}
	};

	// Server-rendered status stays the single source of truth: reload after state changes.
	const reloadSoon = () => {
		sessionStorage.setItem('mcToast', toast.textContent); // Shown again after the reload.
		setTimeout(() => location.reload(), 1200);
	};
	show([sessionStorage.getItem('mcToast')], true);
	sessionStorage.removeItem('mcToast');
	const formData = (form) => {
		const data = {};
		for (const el of form.elements) {
			if (!el.name || (el.type === 'radio' && !el.checked)) continue;
			data[el.name] = el.type === 'checkbox' ? el.checked : el.value;
		}
		return data;
	};

	// Active tab: a black pill that springs over from the tab clicked on the previous page.
	const nav = $('.mc-nav');
	const active = nav && $('a.is-active', nav);
	const pillStart = () => {
		const pill = document.createElement('span');
		const place = (a) => {
			pill.style.left = a.offsetLeft + 'px';
			pill.style.width = a.offsetWidth + 'px';
		};
		pill.className = 'mc-pill';
		nav.prepend(pill);
		active.classList.add('has-pill');
		pill.style.transition = 'none';
		place($('a[data-tab="' + CSS.escape(sessionStorage.getItem('mcTab') || '') + '"]', nav) || active);
		sessionStorage.removeItem('mcTab');
		requestAnimationFrame(() => requestAnimationFrame(() => {
			pill.style.transition = '';
			place(active);
		}));
		active.scrollIntoView({ inline: 'center', block: 'nearest' });
		nav.addEventListener('click', (e) => e.target.closest('a') && sessionStorage.setItem('mcTab', active.dataset.tab));
		addEventListener('resize', () => place(active));
		if (document.fonts) document.fonts.ready.then(() => place(active));
	};
	// Tabs are prerendered on hover: start the slide when the page is actually shown.
	if (active) document.prerendering ? addEventListener('prerenderingchange', pillStart, { once: true }) : pillStart();

	// Ripple from the press point on every button.
	root.addEventListener('pointerdown', (e) => {
		const b = e.target.closest('.mc-btn');
		if (!b || reduced) return;
		const r = b.getBoundingClientRect();
		const s = Math.max(r.width, r.height);
		const i = document.createElement('i');
		i.className = 'mc-rip';
		i.style.cssText = 'width:' + s + 'px;height:' + s + 'px;left:' + (e.clientX - r.left - s / 2) + 'px;top:' + (e.clientY - r.top - s / 2) + 'px';
		b.append(i);
		setTimeout(() => i.remove(), 600);
	});

	// Segmented controls: a knob slides under the checked choice.
	const knob = (seg) => {
		const k = $('.mc-knob', seg);
		const lab = $('input:checked', seg)?.parentElement;
		if (!k || !lab) return;
		k.style.left = lab.offsetLeft + 'px';
		k.style.width = lab.offsetWidth + 'px';
	};
	const knobs = () => $$('.mc-seg.has-knob').forEach(knob);
	$$('.mc-seg').forEach((seg) => {
		seg.insertAdjacentHTML('afterbegin', '<i class="mc-knob" aria-hidden="true"></i>');
		seg.classList.add('has-knob');
		seg.addEventListener('change', () => knob(seg));
	});
	knobs();
	addEventListener('resize', knobs);
	if (document.fonts) document.fonts.ready.then(knobs);

	// Lists: the textarea stays in the form (one value per line); chips edit it.
	const tagLists = $$('[data-mc-tags]').map((field) => {
		const area = $('textarea', field);
		const box = document.createElement('div');
		const input = document.createElement('input');
		box.className = 'mc-tags';
		input.type = 'text';
		input.placeholder = area.placeholder.split('\n')[0];
		input.setAttribute('aria-label', field.closest('.mc-row')?.querySelector('label')?.textContent || '');
		const values = () => area.value.split('\n').map((v) => v.trim()).filter(Boolean);
		const write = (list) => {
			area.value = list.join('\n');
			area.dispatchEvent(new Event('input', { bubbles: true }));
			draw();
		};
		const draw = () => {
			$$('.mc-chip', box).forEach((c) => c.remove());
			for (const v of values()) {
				const chip = document.createElement('span');
				const x = document.createElement('button');
				chip.className = 'mc-chip';
				chip.textContent = v;
				x.type = 'button';
				x.textContent = '×';
				x.title = cfg.remove || '×';
				x.addEventListener('click', () => write(values().filter((y) => y !== v)));
				chip.append(x);
				box.insertBefore(chip, input);
			}
		};
		const add = (text) => {
			const fresh = text.split(/[\n,]/).map((v) => v.trim()).filter(Boolean);
			if (fresh.length) write([...new Set([...values(), ...fresh])]);
		};
		input.addEventListener('keydown', (e) => {
			if ((e.key === 'Enter' || e.key === ',') && input.value.trim()) {
				e.preventDefault();
				add(input.value);
				input.value = '';
			} else if (e.key === 'Enter') {
				e.preventDefault();
			} else if (e.key === 'Backspace' && !input.value && values().length) {
				write(values().slice(0, -1));
			}
		});
		input.addEventListener('paste', (e) => {
			const text = (e.clipboardData || window.clipboardData).getData('text');
			if (/[\n,]/.test(text)) {
				e.preventDefault();
				add(text);
			}
		});
		input.addEventListener('blur', () => {
			if (input.value.trim()) {
				add(input.value);
				input.value = '';
			}
		});
		box.addEventListener('click', (e) => e.target === box && input.focus());
		box.append(input);
		area.hidden = true;
		field.append(box);
		draw();
		return draw;
	});

	// Unsaved changes: a floating bar with a counter, Save and Undo.
	const bar = document.createElement('div');
	bar.className = 'mc-savebar';
	bar.setAttribute('role', 'region');
	bar.setAttribute('aria-label', cfg.unsaved);
	bar.innerHTML = '<span></span><div><button type="button" class="mc-btn mc-btn-ghost mc-btn-sm" data-undo></button><button type="button" class="mc-btn mc-btn-x mc-btn-sm" data-save></button></div>';
	$('span', bar).textContent = cfg.unsaved;
	$('span', bar).append(document.createElement('b'));
	$('[data-undo]', bar).textContent = cfg.undo;
	$('[data-save]', bar).textContent = cfg.save;
	root.append(bar);
	const forms = $$('form[data-mc-form]');
	const initial = new Map(forms.map((f) => [f, formData(f)]));
	let dirtyForm = null;
	const dirtyCount = (f) => {
		const now = formData(f), was = initial.get(f);
		return Object.keys(now).filter((k) => String(now[k]) !== String(was[k])).length;
	};
	const refresh = () => {
		$$('.mc-range input').forEach((r) => (r.nextElementSibling.textContent = r.value + ' h'));
		let n = 0;
		dirtyForm = null;
		for (const f of forms) {
			const c = dirtyCount(f);
			if (c) dirtyForm = f;
			n += c;
		}
		$('b', bar).textContent = n;
		bar.classList.toggle('is-show', n > 0);
		if (active) {
			let dot = $('.mc-dot', active);
			if (n && !dot) active.insertAdjacentHTML('beforeend', '<span class="mc-dot"></span>');
			dot = $('.mc-dot', active);
			if (dot) n ? (dot.textContent = n) : dot.remove();
		}
	};
	root.addEventListener('input', (e) => e.target.form?.matches('[data-mc-form]') && refresh());
	root.addEventListener('change', (e) => e.target.form?.matches('[data-mc-form]') && refresh());
	$('[data-save]', bar).addEventListener('click', () => dirtyForm && dirtyForm.requestSubmit());
	$('[data-undo]', bar).addEventListener('click', () => {
		forms.forEach((f) => f.reset());
		$$('.mc-tags input').forEach((i) => (i.value = ''));
		tagLists.forEach((draw) => draw());
		requestAnimationFrame(() => {
			knobs();
			refresh();
		});
	});
	addEventListener('beforeunload', (e) => {
		if (bar.classList.contains('is-show') && !root.dataset.saving) e.preventDefault();
	});

	// Setting search: this page first, then every tab (index fetched once, on first use).
	const find = $('#mc-find');
	let index = null;
	const results = document.createElement('ul');
	results.className = 'mc-results';
	results.hidden = true;
	find?.closest('.mc-find').append(results);
	// While typing only mark the match: scrolling would carry the search box off screen.
	const highlight = (row, scroll = true) => {
		$$('.mc-row.is-hit').forEach((r) => r.classList.remove('is-hit'));
		row.classList.add('is-hit');
		if (scroll) row.scrollIntoView({ block: 'center', behavior: reduced ? 'auto' : 'smooth' });
	};
	const norm = (s) => s.toLowerCase();
	document.addEventListener('keydown', (e) => {
		if (e.key === '/' && find && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) {
			e.preventDefault();
			find.focus();
		}
	});
	let loading = null;
	// A failed fetch is forgotten, so the next keystroke tries again.
	const load = () => (loading ||= call('search-index', null, 'GET').then((d) => (d ? (index = d.items || []) : ((loading = null), (index = [])))));
	find?.addEventListener('focus', load, { once: true });
	find?.addEventListener('input', async () => {
		const q = norm(find.value.trim());
		results.hidden = true;
		results.textContent = '';
		if (q.length < 2) return;
		await load();
		if (norm(find.value.trim()) !== q) return; // A newer keystroke took over.
		const here = $$('[data-mc-row]').find((r) => norm(r.textContent).includes(q));
		if (here) highlight(here, false);
		const hits = (index || []).filter((i) => norm(i.label + ' ' + i.help).includes(q)).slice(0, 6);
		for (const h of hits) {
			const li = document.createElement('li');
			const a = document.createElement('a');
			a.href = cfg.page + h.tab + '&mc-find=' + encodeURIComponent(h.key);
			a.dataset.key = h.key;
			a.textContent = h.label;
			const small = document.createElement('small');
			small.textContent = h.tabLabel;
			a.append(small);
			li.append(a);
			results.append(li);
		}
		results.hidden = !hits.length;
	});
	find?.addEventListener('keydown', (e) => {
		if (e.key === 'Enter') {
			const hit = $('.mc-row.is-hit'); // A match on this page wins.
			hit ? (highlight(hit), (results.hidden = true)) : $('a', results)?.click();
		}
		if (e.key === 'Escape') results.hidden = true;
	});
	// A result on this tab: scroll to it, no reload.
	results.addEventListener('click', (e) => {
		const a = e.target.closest('a');
		const row = a && $('[data-mc-row="' + CSS.escape(a.dataset.key) + '"]');
		if (!row) return;
		e.preventDefault();
		results.hidden = true;
		highlight(row);
	});
	const wanted = new URLSearchParams(location.search).get('mc-find');
	const wantedRow = wanted && $('[data-mc-row="' + CSS.escape(wanted) + '"]');
	if (wantedRow) setTimeout(() => highlight(wantedRow), 400);

	// Dashboard: numbers count up, bars fill, the wordmark races again on click, the dark card tilts.
	const countTo = (el, to, ms = 1100) => {
		const from = +el.textContent.replace(/\D/g, '') || 0;
		if (reduced || from === to) return void (el.textContent = to.toLocaleString());
		const t0 = performance.now();
		const step = (t) => {
			const p = Math.min(1, (t - t0) / ms);
			el.textContent = Math.round(from + (to - from) * (1 - Math.pow(1 - p, 4))).toLocaleString();
			if (p < 1) requestAnimationFrame(step);
		};
		requestAnimationFrame(step);
	};
	$$('[data-count]').forEach((el) => {
		el.textContent = '0';
		setTimeout(() => countTo(el, +el.dataset.count), 350);
	});
	setTimeout(() => $$('.mc-bar i').forEach((b) => b.classList.add('is-go')), 400);
	$('[data-mc-word]')?.addEventListener('click', (e) => {
		const w = e.currentTarget;
		w.classList.remove('is-zoom');
		void w.offsetWidth;
		w.classList.add('is-zoom');
	});
	const tilt = $('[data-mc-tilt]');
	if (tilt && !reduced) {
		tilt.addEventListener('mousemove', (e) => {
			const r = tilt.getBoundingClientRect(), x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
			tilt.style.transform = 'rotateX(' + (0.5 - y) * 6 + 'deg) rotateY(' + (x - 0.5) * 8 + 'deg)';
			tilt.style.setProperty('--mx', x * 100 + '%');
			tilt.style.setProperty('--my', y * 100 + '%');
		});
		tilt.addEventListener('mouseleave', () => (tilt.style.transform = ''));
	}
	const onCount = $('[data-mc-on]');
	let boosting = Promise.resolve();
	// One save at a time (settings are read-merge-write); chips go busy at once so a double click sends nothing twice.
	const boost = (keys) => {
		const chips = keys.map((k) => $('[data-mc-boost="' + k + '"]')).filter(Boolean);
		chips.forEach((c) => (c.disabled = true));
		boosting = boosting.then(() => boostNow(keys, chips));
	};
	const boostNow = async (keys, chips) => {
		const ok = await call('settings', Object.fromEntries(keys.map((k) => [k, true])));
		chips.forEach((c) => (c.disabled = false));
		if (!ok) return;
		chips.forEach((c) => c.classList.add('is-on'));
		if (onCount) {
			const total = +onCount.closest('[data-mc-total]').dataset.mcTotal;
			const n = Math.min(total, +onCount.dataset.count + keys.length);
			onCount.dataset.count = n;
			countTo(onCount, n, 500);
			const barEl = onCount.closest('.mc-stat').querySelector('.mc-bar i');
			if (barEl) barEl.style.setProperty('--w', (n / total) * 100 + '%');
		}
		if (!$('.mc-boost:not(.is-on)')) confetti();
	};
	const confetti = () => {
		if (reduced) return;
		for (let i = 0; i < 40; i++) {
			const c = document.createElement('i');
			c.className = 'mc-confetti';
			c.style.cssText = 'left:' + Math.random() * 100 + 'vw;background:' + ['#ff4f1f', '#121212', '#f4c430', '#fff'][i % 4] + ';animation-duration:' + (1.4 + Math.random() * 1.4) + 's;animation-delay:' + Math.random() * 0.3 + 's;border-radius:' + (i % 3 ? '2px' : '50%');
			document.body.append(c);
			setTimeout(() => c.remove(), 3200);
		}
	};
	const badges = (d) => {
		const box = $('[data-mc-badges]');
		if (!box) return;
		box.textContent = '';
		const add = (text, hot) => {
			const b = document.createElement('span');
			b.className = 'mc-badge' + (hot ? ' is-hot' : '');
			b.style.setProperty('--d', box.children.length);
			b.textContent = text;
			box.append(b);
		};
		add(d.error || d.state || cfg.noHeader, /^HIT/.test(d.state || ''));
		if (d.encoding) add(d.encoding === 'br' ? 'Brotli' : d.encoding);
		if (d.bytes) add(d.bytes < 1024 ? d.bytes + ' B' : Math.round(d.bytes / 1024) + ' KB');
		if (d.age !== null && d.age !== undefined) add(cfg.age.replace('%s', d.age));
		add(d.ms + ' ms');
	};

	// Setup wizard: check, choose, apply. Server files change only on the last button.
	const wz = $('#mc-wizard');
	if (wz) {
		const wzStep = (n) => {
			$$('[data-wz]', wz).forEach((s) => (s.hidden = +s.dataset.wz !== n));
			$$('.mc-steps i', wz).forEach((i, x) => (i.className = x < n ? 'is-ok' : x === n ? 'is-on' : ''));
			if (n === 0) {
				const list = $('.mc-checks', wz);
				list.classList.remove('is-anim');
				$$('li', list).forEach((li, i) => li.style.setProperty('--d', i + 2));
				void list.offsetWidth;
				list.classList.add('is-anim');
			}
			$('[data-wz="' + n + '"] button:not([disabled])', wz)?.focus();
		};
		let last = null;
		const wzOpen = () => {
			last = document.activeElement;
			// Reopened after a run (failed, or closed without reload): start from a clean step 3.
			done.disabled = true;
			done.textContent = doneLabel;
			delete done.dataset.reload;
			$('.mc-go', wz).hidden = false;
			msg.textContent = msgLabel;
			barW.style.width = '';
			wz.hidden = false;
			requestAnimationFrame(() => wz.classList.add('is-show'));
			wzStep(0);
		};
		const wzHide = () => {
			wz.classList.remove('is-show');
			setTimeout(() => (wz.hidden = true), 350);
			last?.focus();
		};
		let applying = false;
		const wzClose = () => {
			if (applying) return;
			call('wizard', { level: 'close' });
			wzHide();
		};
		// Shows the outcome of enable; exposed on the dialog so it can be checked by hand.
		const msg = $('[data-wz-msg]', wz), barW = $('[data-wz-bar]', wz), done = $('[data-wz-done]', wz);
		const doneLabel = done.textContent, msgLabel = msg.textContent;
		wz.result = (d) => {
			applying = false;
			barW.style.width = '100%';
			msg.textContent = (d.messages || []).join(' ') || (d.ok ? '' : cfg.error);
			done.disabled = false;
			if (d.ok) {
				done.dataset.reload = '1';
				confetti();
			} else {
				done.textContent = cfg.close;
				$('.mc-go', wz).hidden = true;
			}
			done.focus();
		};
		wz.addEventListener('click', async (e) => {
			if (e.target === wz || e.target.closest('[data-wz-close]')) return wzClose();
			if (e.target.closest('[data-wz-next]')) return wzStep(1);
			if (e.target.closest('[data-wz-back]')) return wzStep(0);
			if (e.target.closest('[data-wz-done]')) return done.dataset.reload ? location.reload() : wzHide();
			if (!e.target.closest('[data-wz-go]')) return;
			const level = $('input[name="mc-level"]:checked', wz).value;
			if (level === 'manual') {
				if (await call('wizard', { level })) location.href = cfg.page + 'cacheoosh-optimize';
				return;
			}
			applying = true;
			wzStep(2);
			msg.focus();
			let p = 0;
			const tick = setInterval(() => (barW.style.width = (p = Math.min(90, p + 3)) + '%'), 120);
			const saved = await call('wizard', { level });
			const on = saved && (await call('enable'));
			clearInterval(tick);
			wz.result(on || { ok: false, messages: [toast.textContent || cfg.error] });
		});
		wz.addEventListener('keydown', (e) => {
			if (e.key === 'Escape') return wzClose();
			if (e.key !== 'Tab') return;
			const f = $$('button:not([disabled]),input:checked', wz).filter((el) => el.offsetParent);
			if (!f.length) return;
			const first = f[0], end = f[f.length - 1];
			if (e.shiftKey && document.activeElement === first) (e.preventDefault(), end.focus());
			else if (!e.shiftKey && document.activeElement === end) (e.preventDefault(), first.focus());
		});
		root.addEventListener('click', (e) => e.target.closest('[data-mc-wizard]') && wzOpen());
		if (wz.hasAttribute('data-open')) wzOpen();
	}

	// Preload tab: the queue counts down live while pages are being fetched.
	const queue = $('[data-mc-queue]');
	if (queue && +queue.textContent.replace(/\D/g, '')) {
		// Every 3 s while the queue moves; backs off to 30 s while it is paused or stuck.
		let delay = 3000, prev = null;
		const poll = async () => {
			if (!document.hidden) {
				const r = await fetch(cfg.root + 'status', { headers: { 'X-WP-Nonce': cfg.nonce } }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
				if (!r) return;
				countTo(queue, r.queue, 600);
				if (!r.queue) return;
				delay = r.paused || r.queue === prev ? Math.min(30000, Math.max(10000, delay * 2)) : 3000;
				prev = r.queue;
			}
			setTimeout(poll, delay);
		};
		setTimeout(poll, delay);
	}

	root.addEventListener('click', async (e) => {
		const one = e.target.closest('[data-mc-boost]');
		if (one) {
			if (!one.classList.contains('is-on') && !one.disabled) boost([one.dataset.mcBoost]);
			return;
		}
		if (e.target.closest('[data-mc-boost-all]')) {
			const keys = $$('.mc-boost:not(.is-on):not(:disabled)').map((b) => b.dataset.mcBoost);
			if (keys.length) boost(keys);
			return;
		}
		const mode = e.target.closest('[data-mc-mode]');
		if (mode) {
			if (mode.classList.contains('is-cur') || mode.disabled) return;
			$$('[data-mc-mode]').forEach((m) => (m.disabled = true));
			mode.classList.add('is-busy');
			const r = await call('mode', { mode: mode.dataset.mcMode });
			if (r) return reloadSoon();
			mode.classList.remove('is-busy');
			$$('[data-mc-mode]').forEach((m) => (m.disabled = m.hasAttribute('data-off')));
			return;
		}
		const btn = e.target.closest('[data-mc]');
		if (btn) {
			const action = btn.dataset.mc;
			if (btn.classList.contains('is-busy') || (cfg.confirm[action] && !confirm(cfg.confirm[action]))) return;
			// Not disabled: Firefox keeps that across the reload.
			btn.classList.add('is-busy');
			if (await call(action)) return reloadSoon();
			btn.classList.remove('is-busy');
			return;
		}
		const clean = e.target.closest('[data-mc-clean]');
		if (clean) {
			const task = clean.dataset.mcClean;
			const what = clean.closest('li')?.querySelector('span')?.textContent || task;
			if (!confirm(cfg.confirm.clean.replace('%s', what))) return;
			const count = $('[data-mc-count="' + task + '"]');
			clean.disabled = true;
			// Batches until done; each request is time-boxed on the server.
			for (let left = 1, prev = -1; left > 0 && left !== prev; ) {
				prev = left;
				const data = await call('db', { task });
				if (!data) break;
				left = data.remaining;
				count.textContent = left.toLocaleString();
			}
			clean.disabled = count.textContent === '0';
			return;
		}
		if (e.target.closest('[data-mc-export]')) {
			const data = await call('export', null, 'GET');
			if (!data) return;
			const a = document.createElement('a');
			a.href = URL.createObjectURL(new Blob([JSON.stringify({ cacheoosh: 1, settings: data }, null, 2)], { type: 'application/json' }));
			a.download = 'cacheoosh-settings-' + location.hostname + '.json';
			a.click();
			URL.revokeObjectURL(a.href);
		}
	});

	root.addEventListener('change', async (e) => {
		const input = e.target.closest('[data-mc-import]');
		if (!input || !input.files[0]) return;
		try {
			const json = JSON.parse(await input.files[0].text());
			// Split: renamed builds read old files.
			if (!json || (json.cacheoosh ?? json['my' + 'cache']) !== 1 || !json.settings || typeof json.settings !== 'object' || Array.isArray(json.settings)) throw new Error();
			if (await call('settings', json.settings)) reloadSoon();
		} catch (err) {
			show([cfg.badJson], false);
		}
		input.value = '';
	});

	root.addEventListener('submit', async (e) => {
		const form = e.target;
		e.preventDefault();
		if (form.matches('[data-mc-form]')) {
			root.dataset.saving = '1';
			if (await call('settings', formData(form))) reloadSoon();
			else delete root.dataset.saving;
		} else if (form.dataset.mcAction) {
			const ok = await call(form.dataset.mcAction, formData(form));
			if (ok && form.dataset.mcAction === 'purge') form.reset();
			if (ok && form.dataset.mcAction === 'check') badges(ok);
		}
	});
})();
