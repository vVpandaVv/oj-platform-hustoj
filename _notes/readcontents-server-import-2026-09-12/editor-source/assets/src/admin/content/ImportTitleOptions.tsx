import type { PackageImportPreviewResult } from "./types";

export function ImportTitleOptions({ preview, checked, disabled, onChange }: {
  preview: PackageImportPreviewResult;
  checked: boolean;
  disabled: boolean;
  onChange: (checked: boolean) => void;
}) {
  const changes = (preview.containerTitles ?? []).filter(item => item.existingTitle !== item.incomingTitle);
  if (!changes.length) return null;
  const labels = { topic: "주제", chapter: "챕터", section: "장" };
  return <div className="my-4 min-w-0 space-y-2 border-y border-slate-200 py-3">
    <label className="flex items-start gap-2 text-sm font-semibold text-slate-900">
      <input className="mt-1 shrink-0" type="checkbox" checked={checked} disabled={disabled} onChange={event => onChange(event.target.checked)} />
      <span>기존 주제·챕터·장 제목 갱신 ({changes.length}개)</span>
    </label>
    <details className="text-sm">
      <summary className="cursor-pointer text-slate-700">목차 제목 변경 내역</summary>
      <ul className="mt-2 divide-y divide-slate-200">
        {changes.map(item => <li key={item.sourceId} className="min-w-0 break-words py-2">
          <span className="text-xs text-slate-500">{labels[item.type]}</span>
          <div className="text-slate-600">현재: {item.existingTitle}</div>
          <div className="text-slate-950">변경: {item.incomingTitle}</div>
        </li>)}
      </ul>
    </details>
  </div>;
}
