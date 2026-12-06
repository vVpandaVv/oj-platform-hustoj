<?php
declare(strict_types=1);

// Loaded only after ai-site.php validates the disposable site, DB, and secret.
if (!isset($parent,$insert,$time,$wpdb)) exit(2);
$pid=static fn(int $n):string=>str_pad((string)$n,26,'0',STR_PAD_LEFT);
$refs=[
    'worksheet'=>['oj_ai_worksheet_evaluations',7102,$pid(4)],
    'submission'=>['oj_ai_submission_evaluations',7101,$parent['public_id']],
    'run'=>['oj_ai_evaluation_runs',7201,$pid(5)],
];
switch ($argv[1]) {
    case 'seed-grades':
        $worksheet=$parent;
        unset($worksheet['submission_revision_public_id'],$worksheet['submission_revision_hash'],
            $worksheet['worksheet_publication_public_id'],$worksheet['publication_hash']);
        $worksheet=array_replace($worksheet,['id'=>7102,'public_id'=>$pid(4),'idempotency_key'=>'fixture-worksheet',
            'worksheet_revision_public_id'=>$pid(11),'worksheet_revision_hash'=>hash('sha256','worksheet')]);
        $insert('oj_ai_worksheet_evaluations',$worksheet);
        foreach (['submission','worksheet'] as $index=>$type) {
            $run=7201+$index;
            $insert('oj_ai_evaluation_runs',[
                'id'=>$run,'public_id'=>$pid(5+$index),'subject_type'=>$type,'evaluation_public_id'=>$refs[$type][2],
                'run_no'=>1,'state'=>'completed','task_key'=>'fixture','operation_key'=>'fixture','contract_version'=>'v1',
                'input_schema_version'=>'v1','output_schema_version'=>'v1','input_digest'=>hash('sha256',$type),
                'idempotency_key'=>'fixture-'.$type,'correlation_id'=>'fixture-'.$type,'available_at_utc'=>$time,'queued_at_utc'=>$time,
                'created_by_user_id'=>1,'created_at_utc'=>$time,'updated_by_user_id'=>1,'updated_at_utc'=>$time,
            ]);
            $result=[
                'id'=>8201+$index,'public_id'=>$pid(7+$index),'created_by_user_id'=>1,'created_at_utc'=>$time,
                'content_hash'=>hash('sha256',$type),'evaluation_run_id'=>$run,$type.'_evaluation_id'=>$refs[$type][1],
                'output_schema_version'=>'v1','overall_confidence'=>'1.0000','summary'=>'synthetic original '.$type,
                'normalized_result_schema'=>'fixture','normalized_result_version'=>1,'normalized_result_json'=>'{}',
                'normalized_result_hash'=>hash('sha256','{}'),'provider_output_digest'=>hash('sha256','fixture'),
            ];
            $result+=$type==='submission' ? ['candidate_score'=>'87.5','maximum_score'=>100,'abstained'=>0,'safety_flagged'=>0]
                : ['overall_status'=>'complete'];
            $insert('oj_ai_'.$type.'_evaluation_results',$result);
        }
        break;
    case 'edit-grades':
        if ($wpdb->update('oj_ai_submission_evaluation_results',['candidate_score'=>'31.25'],['id'=>8201])!==1
            || $wpdb->update('oj_ai_worksheet_evaluation_results',['summary'=>'synthetic edited worksheet'],['id'=>8202])!==1)
            throw new RuntimeException('Expected two edited grade rows');
        break;
    case 'read-grades':
        $grades=[];
        foreach (['submission'=>8201,'worksheet'=>8202] as $type=>$key) {
            $grades[]=$wpdb->get_row("SELECT * FROM oj_ai_{$type}_evaluation_results WHERE id=$key",ARRAY_A);
        }
        echo 'GRADES '.json_encode($grades,JSON_THROW_ON_ERROR).PHP_EOL;
        break;
    default:
        [$table,$key,$original]=$refs[$argv[2]]??throw new RuntimeException('Unknown fixture parent');
        $value=$argv[1]==='change-parent-id'?$pid(99):$original;
        if ($wpdb->update($table,['public_id'=>$value],['id'=>$key])!==1) throw new RuntimeException('Expected one changed parent identity');
}
