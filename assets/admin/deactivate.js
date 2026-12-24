/* Cacheoosh deactivate dialog (plugins screen only): keep settings, or remove everything first. */
(() => {
	const c = window.cacheooshBye;
	const link = c && document.querySelector('tr[data-plugin="' + c.plugin + '"] .deactivate a');
	if (!link) return;
	const css = '.mcb{position:fixed;inset:0;z-index:100000;display:grid;place-items:center;padding:20px;background:#12121266;backdrop-filter:blur(6px)}'
		+ '.mcb>div{position:relative;width:min(600px,100%);padding:32px;border-radius:26px;background:#f4f1ea;color:#121212;font:15px/1.5 system-ui,sans-serif;animation:mcb .45s cubic-bezier(.34,1.56,.64,1)}'
		+ '.mcb h2{margin:0 0 8px;font:900 40px/1 system-ui,sans-serif;letter-spacing:-.04em}.mcb p{margin:0;color:#6b675e}'
		+ '.mcb .o{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:22px 0}'
		+ '.mcb label{display:block;padding:18px;border-radius:18px;background:#fff;box-shadow:inset 0 0 0 1.5px #cfc9bb;cursor:pointer}'
		+ '.mcb label:has(input:checked){background:#121212;color:#fff}.mcb label:has(input:checked) p{color:#bbb}.mcb input{position:absolute;opacity:0}'
		+ '.mcb label:has(input:focus-visible){outline:3px solid #ff4f1f;outline-offset:2px}.mcb b{display:block;font-size:18px}.mcb .a{display:flex;gap:10px}'
		+ '.mcb button{padding:11px 20px;border:0;border-radius:999px;background:#121212;color:#fff;font:700 14px system-ui;cursor:pointer}'
		+ '.mcb .g{background:none;color:#121212;box-shadow:inset 0 0 0 2px #121212}.mcb .w{background:#ff4f1f}'
		+ '@keyframes mcb{from{opacity:0;transform:translateY(30px) scale(.96)}}'
		+ '@media (max-width:600px){.mcb .o{grid-template-columns:1fr}}@media (prefers-reduced-motion:reduce){.mcb>div{animation:none}}';
	const esc = (s) => s.replace(/[&<>"]/g, (m) => '&#' + m.charCodeAt(0) + ';');
	const opt = (v, [t, d], on) => '<label><input type="radio" name="mcb" value="' + v + '"' + (on ? ' checked' : '') + '><b>' + esc(t) + '</b><p>' + esc(d) + '</p></label>';
	link.addEventListener('click', (e) => {
		e.preventDefault();
		if (!document.getElementById('mcb-css')) document.head.insertAdjacentHTML('beforeend', '<style id="mcb-css">' + css + '</style>');
		const ov = document.createElement('div');
		ov.className = 'mcb';
		ov.innerHTML = '<div role="dialog" aria-modal="true" aria-labelledby="mcb-t"><h2 id="mcb-t">' + esc(c.title) + '</h2><p>' + esc(c.text) + '</p><div class="o">'
			+ opt('keep', c.keep, true) + opt('wipe', c.wipe) + '</div><div class="a"><button type="button" data-go>' + esc(c.go) + '</button><button type="button" class="g" data-x>' + esc(c.cancel) + '</button></div></div>';
		document.body.append(ov);
		const go = ov.querySelector('[data-go]');
		const close = () => (ov.remove(), link.focus());
		go.focus();
		ov.addEventListener('change', () => {
			const wipe = ov.querySelector('input:checked').value === 'wipe';
			go.textContent = wipe ? c.goWipe : c.go;
			go.classList.toggle('w', wipe);
		});
		ov.addEventListener('keydown', (k) => {
			if (k.key === 'Escape' && !go.disabled) close();
			if (k.key !== 'Tab') return;
			// Keep focus inside the dialog.
			const f = [...ov.querySelectorAll('input:checked:not([disabled]),button:not([disabled])')], first = f[0], end = f[f.length - 1];
			if (k.shiftKey && document.activeElement === first) (k.preventDefault(), end.focus());
			else if (!k.shiftKey && document.activeElement === end) (k.preventDefault(), first.focus());
		});
		ov.addEventListener('click', async (k) => {
			if (go.disabled) return; // Removing: no cancel half-way.
			if (k.target === ov || k.target.closest('[data-x]')) return close();
			if (!k.target.closest('[data-go]')) return;
			go.disabled = true;
			if (ov.querySelector('input:checked').value === 'wipe') {
				const radios = ov.querySelectorAll('input');
				radios.forEach((i) => (i.disabled = true)); // The choice is made: no switching to "keep" mid-wipe.
				const r = await fetch(c.root + 'forget', { method: 'POST', headers: { 'X-WP-Nonce': c.nonce } }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
				if (!r || !r.ok) {
					// The user asked for a wipe: never deactivate as if it happened.
					go.disabled = false;
					radios.forEach((i) => (i.disabled = false));
					go.textContent = c.failed;
					return;
				}
			}
			location.href = link.href;
		});
	});
})();
