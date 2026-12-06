// A serialization-only DOM boundary for model/state tests. It preserves opaque
// board markup; actual element movement, canvas and keyboard behavior are tested
// by browser.cjs against the browser's real DOM.
function createElement(tag) {
    const node={nodeType:1,children:[],dataset:{},className:'',attributes:{},textContent:'',
        setAttribute(key,value){this.attributes[key]=value;},
        append(...items){this.children.push(...items);},prepend(...items){this.children.unshift(...items);}};
    Object.defineProperty(node,'innerHTML',{set(markup){this.content={childNodes:[{nodeType:3,outerHTML:markup}]};}});
    Object.defineProperty(node,'outerHTML',{get(){const attrs=Object.entries(node.attributes).map(([k,v])=>` ${k}="${v}"`).join('');return `<${tag} class="${node.className}"${attrs}>${node.textContent}${node.children.map(n=>n.outerHTML||'').join('')}</${tag}>`;}});
    return node;
}
module.exports={createElement};
