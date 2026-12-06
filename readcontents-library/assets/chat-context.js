(function () {
    'use strict';
    var lessonRoute = window.location.pathname + window.location.search;
    function bind() {
        var root = document.querySelector('[data-rcis-reader] article[data-lesson-id]');
        if (!root) return;
        var current = null;
        var connectedUrl = '';
        function select(block) {
            if (!root.isConnected || lessonRoute !== window.location.pathname + window.location.search) return;
            if (!block || !window.OJP || !window.OJP.chatContext) return;
            if (block === current && connectedUrl === window.location.href) return;
            current = block;
            connectedUrl = window.location.href;
            window.OJP.chatContext.connect(root, {
                provider_key: 'addon.readcontents_library.chat',
                page_key: 'addon.readcontents_library.topic',
                resource_type: 'lesson',
                resource_id: root.dataset.lessonId + '.' + block.dataset.rcisChatBlock
            });
        }
        function selectVisible() {
            var blocks = Array.from(root.querySelectorAll('[data-rcis-chat-block]'));
            var visible = blocks.find(function (block) {
                var rect = block.getBoundingClientRect();
                return rect.height > 0 && rect.bottom > 80 && rect.top < window.innerHeight * 0.6;
            });
            select(visible || (current && root.contains(current) ? current : blocks[0]));
        }
        root.addEventListener('click', function (event) {
            select(event.target.closest('[data-rcis-chat-block]'));
        });
        document.addEventListener('ojp:chat-context-selecting', selectVisible);
        // A deferred addon can run before the platform SDK while readyState is interactive.
        if (document.readyState !== 'complete') {
            document.addEventListener('DOMContentLoaded', selectVisible, {once: true});
        }
        selectVisible();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind, {once: true});
    else bind();
}());
