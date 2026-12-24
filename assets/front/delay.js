/**
 * Cacheoosh: runs scripts held as type="text/cacheoosh-delay" on the first interaction, or after data-timeout seconds.
 * HtmlOptimizer inlines it before </body> (minified).
 */
(() => {
	const me = document.currentScript,
		T = +me.dataset.timeout || 0,
		ev = ["keydown", "mousedown", "mousemove", "touchstart", "scroll", "wheel"],
		op = { passive: !0, once: !0 },
		D = document,
		W = window;
	let state = 0,
		click = null,
		dcl = D.readyState !== "loading",
		ld = D.readyState === "complete",
		j0 = 0,
		o0 = null;

	// The real events, so delayed scripts get them only when they already happened (never twice).
	const jq = () => {
		const j = W.jQuery;
		return (j && j._data && (j._data(W, "events") || {}).load) || [];
	};
	D.addEventListener("DOMContentLoaded", () => (dcl = !0));
	W.addEventListener("load", () => {
		ld = !0;
		state === 1 && ((j0 = jq().length), (o0 = W.onload));
	});

	// While delayed scripts load, hold clicks and replay the last one afterwards.
	D.addEventListener(
		"click",
		(e) => {
			if (state === 1 && e.isTrusted) {
				e.preventDefault();
				e.stopImmediatePropagation();
				click = e.target;
			}
		},
		!0
	);

	const run = async () => {
		if (state) return;
		state = 1;
		ev.forEach((n) => removeEventListener(n, run, op));
		const q = [],
			add = EventTarget.prototype.addEventListener,
			old = [...D.querySelectorAll('script[type="text/cacheoosh-delay"]')];
		j0 = jq().length;
		o0 = W.onload;

		// A delayed script that listens for DOMContentLoaded or load after it fired is called once at the end; otherwise the real event reaches it.
		[D, W].forEach(
			(t) =>
				(t.addEventListener = function (n, f, o) {
					f && ((n === "DOMContentLoaded" && dcl) || (n === "load" && t === W && ld)) ? q.push([this, n, f]) : add.call(this, n, f, o);
				})
		);

		// Download all in parallel, run one by one in page order.
		for (const s of old) {
			if (s.src) {
				const l = D.createElement("link");
				l.rel = s.dataset.cacheooshType === "module" ? "modulepreload" : "preload";
				l.as = "script";
				l.href = s.src;
				s.nonce && (l.nonce = s.nonce);
				for (const a of ["crossorigin", "integrity"]) s.hasAttribute(a) && l.setAttribute(a, s.getAttribute(a));
				D.head.appendChild(l);
			}
		}
		try {
			for (const old1 of old) {
				await new Promise((done) => {
					const s = D.createElement("script");
					for (const a of old1.attributes) "type" !== a.name && "data-cacheoosh-type" !== a.name && s.setAttribute(a.name, a.value);
					old1.dataset.cacheooshType && (s.type = old1.dataset.cacheooshType);
					if (old1.src) {
						s.async = !1;
						s.addEventListener("load", done);
						s.addEventListener("error", done);
					} else s.text = old1.text;
					old1.replaceWith(s);
					old1.src || done();
				});
			}
		} finally {
			delete D.addEventListener;
			delete W.addEventListener;
			state = 2;
		}

		const fire = ([t, n, f]) => {
			try {
				const e = new Event(n);
				typeof f === "function" ? f.call(t, e) : f.handleEvent(e);
			} catch (x) {
				setTimeout(() => {
					throw x;
				});
			}
		};
		q.filter((x) => x[1] === "DOMContentLoaded").forEach(fire);
		// jQuery binds the native load listener once, so a delayed $(window).on("load") is found in its own list; same for window.onload.
		const jh = W.jQuery && W.jQuery._data && W.jQuery._data(W, "handle");
		// jQuery's own native listener is in q when its first load handler came after load: skip it, or the handlers below run twice.
		if (ld) {
			q.filter((x) => x[1] === "load" && x[2] !== jh).forEach(fire);
			jq().slice(j0).forEach((h) => fire([W, "load", h.handler]));
			W.onload && W.onload !== o0 && fire([W, "load", W.onload]);
		}
		click && click.isConnected && click.dispatchEvent(new MouseEvent("click", { bubbles: !0, cancelable: !0, view: W }));
	};

	ev.forEach((n) => addEventListener(n, run, op));
	T && addEventListener("load", () => setTimeout(run, 1e3 * T));
})();
