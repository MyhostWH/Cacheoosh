(()=>{const me=document.currentScript,T=+me.dataset.timeout||0,ev=["keydown","mousedown","mousemove","touchstart","scroll","wheel"],op={passive:!0,once:!0};let state=0,click=null;
// While delayed scripts load, hold clicks and replay the last one afterwards.
document.addEventListener("click",e=>{if(state===1&&e.isTrusted){e.preventDefault();e.stopImmediatePropagation();click=e.target}},!0);
const run=async()=>{if(state)return;state=1;ev.forEach(n=>removeEventListener(n,run,op));
for(const old of document.querySelectorAll('script[type="text/mycache-delay"]')){await new Promise(done=>{const s=document.createElement("script");for(const a of old.attributes)"type"!==a.name&&"data-mycache-type"!==a.name&&s.setAttribute(a.name,a.value);old.dataset.mycacheType&&(s.type=old.dataset.mycacheType);if(old.src){s.async=!1;s.addEventListener("load",done);s.addEventListener("error",done)}else s.text=old.text;old.replaceWith(s);old.src||done()})}
// Scripts that waited for these events now get them.
document.dispatchEvent(new Event("DOMContentLoaded",{bubbles:!0}));window.dispatchEvent(new Event("load"));state=2;click&&click.isConnected&&click.click()};
ev.forEach(n=>addEventListener(n,run,op));T&&addEventListener("load",()=>setTimeout(run,1e3*T))})();
