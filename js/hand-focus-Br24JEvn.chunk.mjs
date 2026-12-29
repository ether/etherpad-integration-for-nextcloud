const l=(t,n,{preventScroll:c=!1}={})=>{if(document.activeElement?.matches("input, textarea, select, [contenteditable]"))return;const e=(t instanceof HTMLElement?t.querySelector("a, button"):null)||n;e instanceof HTMLElement&&(e===n&&(e.tabIndex=-1),e.focus({preventScroll:c}))};export{l as h};
//# sourceMappingURL=hand-focus-Br24JEvn.chunk.mjs.map
