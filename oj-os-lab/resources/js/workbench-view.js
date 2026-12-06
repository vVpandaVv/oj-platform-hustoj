/** Presentation only. Hardware microsteps, algorithm sessions and saved checkpoints stay in app. */
export function osWorkbench({button:btn}) {
    return `<p data-boot role="status">운영체제 실습을 준비하고 있습니다.</p>
    <div class="osv-shell" hidden>
      <header class="osv-header ojp-workspace__header" data-workbench-bar aria-label="운영체제 작업줄">
        <div class="ojp-workspace__identity"><label class="os-project">실험 이름<input class="ojp-input" aria-label="프로젝트 이름" data-title maxlength="80"></label><span class="os-save-state" data-save-state role="status">새 실험</span></div>
        <div class="os-actions ojp-workspace__actions">${btn('save-server','서버 저장','class="os-primary"')}${btn('projects','프로젝트')}${btn('examples','예제')}${btn('tools','실습 도구')}</div>
        <details class="os-context-menu" data-mode-menu><summary data-current-mode>장치 구조 · 처음 배우기</summary><div class="os-learning-bar"><nav class="osh-mode-tabs" role="tablist" aria-label="실습 영역">${btn('lab-mode','장치 구조','role="tab" data-mode="hardware"')}${btn('lab-mode','운영체제 알고리즘','role="tab" data-mode="algorithms"')}</nav><div class="os-level-control" role="group" aria-label="학습 수준"><span>학습 수준</span>${btn('view-level','처음 배우기','data-level="intro" aria-pressed="true"')}${btn('view-level','초보용','data-level="basic" aria-pressed="false"')}${btn('view-level','고급용','data-level="advanced" aria-pressed="false"')}<small data-level-description>핵심 흐름</small></div></div></details>
      </header>
      <div class="os-notice ojp-notice ojp-notice--warning" role="alert" data-notice hidden></div>
      <div class="osv-context ojp-workspace__toolbar" data-policy-area></div>
      <section class="osv-instrument ojp-workspace__body" aria-label="시뮬레이션과 재생 제어">
        <header class="osv-toolbar"><div class="os-row">${btn('play','▶ 실행','class="os-primary" data-play')}${btn('previous','← 이전 틱','data-previous')}${btn('next','다음 틱 →')}${btn('event','다음 사건')}<label class="os-speed-label">재생 속도<select class="ojp-select" aria-label="재생 속도" data-speed><option value="0.25">아주 느리게</option><option value="1">느리게</option><option value="5">보통</option><option value="20">빠르게</option></select></label></div><div class="os-row"><span class="os-clock" data-clock>0 <small>틱</small></span>${btn('compare','알고리즘 비교','data-algorithm-only')}${btn('settings','컴퓨터 설정')}</div></header>
        <main class="osv-stage ojp-workspace__main" data-workspace tabindex="0" aria-label="시뮬레이션 작업 영역"></main>
        <footer class="osv-transport"><span data-position>0 / 0틱</span><input type="range" min="0" max="0" value="0" aria-label="공통 틱 커서" data-timeline><span data-run-status>준비 중</span></footer>
      </section>
      <footer class="osv-status ojp-workspace__footer"><span data-summary></span><span role="status" data-feedback></span></footer>
    </div>
    <dialog data-dialog class="os-workbench-dialog"><header class="os-dialog-title"><h2 data-dialog-title></h2>${btn('close-dialog','닫기','aria-label="창 닫기"')}</header><div class="os-dialog-body" data-dialog-body></div></dialog><input type="file" accept=".json,.oslab,application/json" data-import hidden>`;
}
