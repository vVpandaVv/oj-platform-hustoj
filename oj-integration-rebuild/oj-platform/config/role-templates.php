<?php

declare(strict_types=1);

/*
 * D-014: operator-made roles. One place for the role editor's capability
 * groups (Korean names and where each permission applies) and for the
 * recommended templates, so later phases (school-scoped submissions, the
 * 정리해 옮기기 migration) reuse the same data.
 *
 * scope: 'school' = only within the holder's schools, 'site' = the whole site.
 */

$teacher = [
    'oj_access_console',
    // 수업
    'oj_manage_classes', 'oj_create_classes', 'oj_edit_classes', 'oj_manage_class_members', 'oj_view_class_reports', 'oj_export_classes',
    // 그룹
    'oj_create_groups', 'oj_manage_own_groups',
    // 대회
    'oj_manage_contests', 'oj_create_contests', 'oj_edit_contests', 'oj_manage_contest_participants', 'oj_view_contest_reports', 'oj_export_contests',
    // 문제 출제 (결정 1: 삭제·번호 변경·XML 제외)
    'oj_manage_problems', 'oj_create_problems', 'oj_edit_problems', 'oj_manage_testcases', 'oj_manage_problem_books', 'oj_manage_quizzes', 'oj_view_hidden_problems',
    // 담당 수업·대회의 제출은 수업·대회 담당자 지정으로 보입니다. 제출 조회 권한은 '제출 관리'와 함께일 때만
    // 효과가 있어 견본에 넣지 않습니다(2.8.0부터 제출 권한은 자기 학교 제출에만 적용됩니다).
];

return [
    // Never offered in the editor: site operators stay administrators, and
    // console access is added automatically.
    'excluded_capabilities' => ['oj_manage_schools', 'oj_access_console'],

    'capability_groups' => [
        'auth' => ['label' => '사용자 관리', 'scope' => 'school'],
        'registration' => ['label' => '가입 승인·가입 정책', 'scope' => 'site'],
        'permission' => ['label' => '역할 배정', 'scope' => 'school'],
        'classes' => ['label' => '수업', 'scope' => 'school'],
        'groups' => ['label' => '그룹', 'scope' => 'school'],
        'contests' => ['label' => '대회', 'scope' => 'school'],
        'problems' => ['label' => '문제', 'scope' => 'school'],
        'testcase_tools' => ['label' => '테스트 데이터', 'scope' => 'school'],
        'problem_books' => ['label' => '문제집', 'scope' => 'school'],
        'quizzes' => ['label' => '퀴즈', 'scope' => 'school'],
        'problem_ai_assist' => ['label' => '문제 AI 지원', 'scope' => 'school'],
        // D-014 decision 2 (2.8.0): 제출의 학교 = 대회 → 수업 → 문제의 학교. 학교 밖 제출은 사이트 운영자만.
        'submissions' => ['label' => '제출', 'scope' => 'school'],
        'ai_feedback' => ['label' => 'AI 피드백', 'scope' => 'site'],
        'board' => ['label' => '게시판', 'scope' => 'site'],
        'notices' => ['label' => '공지', 'scope' => 'site'],
        'messaging' => ['label' => '쪽지', 'scope' => 'site'],
        'settings' => ['label' => '사이트 설정', 'scope' => 'site'],
        'migration' => ['label' => '데이터 이전', 'scope' => 'site'],
    ],

    // Permissions whose reach differs from their group.
    'capability_scopes' => [
        'oj_view_deleted_users' => 'site',
        'oj_permanently_delete_users' => 'site',
        'oj_approve_user_registrations' => 'school',
        // 제출 설정(언어·화면)은 사이트에 하나뿐입니다.
        'oj_manage_submission_settings' => 'site',
    ],

    'templates' => [
        'teacher' => [
            'label' => '교사',
            'description' => '수업·그룹·대회 운영, 문제 출제, 수업용 애드온 운영',
            'capabilities' => $teacher,
            // 운영 for every addon that has a teacher level; 참여 off.
            'addon_teacher_level' => 'operate',
            'addon_participate' => false,
        ],
        'school_operator' => [
            'label' => '학교 운영 담당',
            'description' => '교사 권한에 더해 자기 학교 사용자 관리·가입 승인과 제출 조회·재채점',
            'capabilities' => array_merge($teacher, [
                'oj_manage_users', 'oj_create_users', 'oj_edit_users', 'oj_deactivate_users', 'oj_approve_user_registrations',
                // 2.8.0부터 제출은 자기 학교 범위: 조회·재채점만, 삭제는 넣지 않습니다.
                'oj_manage_submissions', 'oj_view_submission_detail', 'oj_view_submission_code', 'oj_rejudge_submissions',
            ]),
            'addon_teacher_level' => 'operate',
            'addon_participate' => false,
        ],
    ],
];
