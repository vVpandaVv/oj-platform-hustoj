(() => {
    const url=new URL('app.js',document.currentScript.src);url.searchParams.set('v','1.1.0-rc.2');
    import(url.href).catch(()=>document.querySelectorAll('[data-os-lab]').forEach(root=>{root.textContent='운영체제 실습을 불러오지 못했습니다. 새로고침 후 다시 시도하세요.';}));
})();
