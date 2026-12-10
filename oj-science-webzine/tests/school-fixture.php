<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine\Tests;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonSchoolGatewayV1,AddonSchoolDefaultV1,AddonTeacherDefaultV1,AddonSharedItemV1};

/** Synthetic school facts; never connects to a school database. */
final class SchoolFixture implements AddonSchoolGatewayV1
{
    public function schoolKeysOf(int $userId):array{return [7];}
    public function homeSchoolKey(int $userId):int{return 7;}
    public function isSchoolAdmin(int $userId, int $schoolKey):bool{return $userId===1;}
    public function isSiteOperator(int $userId):bool{return $userId===1;}
    public function schoolName(int $schoolKey):string{return '검증 학교';}
    public function belongsTo(int $userId, int $schoolKey):bool{return in_array($userId,[1,2],true)&&$schoolKey===7;}
    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false):void{$GLOBALS['site_changes'][]=[$actorUserId,$key,$before,$after];}
    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after):void{$GLOBALS['school_changes'][]=[$actorUserId,$schoolKey,$key,$before,$after];}
    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn):AddonSchoolDefaultV1{throw new \LogicException('Unused school fixture method.');}
    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn):AddonTeacherDefaultV1{throw new \LogicException('Unused school fixture method.');}
    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value):int{throw new \LogicException('Unused school fixture method.');}
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value):void{throw new \LogicException('Unused school fixture method.');}
    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey):void{throw new \LogicException('Unused school fixture method.');}
    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey):void{throw new \LogicException('Unused school fixture method.');}
    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey):array{throw new \LogicException('Unused school fixture method.');}
    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath):string{throw new \LogicException('Unused school fixture method.');}
    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null):AddonSharedItemV1{throw new \LogicException('Unused school fixture method.');}
    public function sharedItem(string $itemType, int $itemId):?AddonSharedItemV1{throw new \LogicException('Unused school fixture method.');}
    public function canViewShared(int $userId, string $itemType, int $itemId):?bool{throw new \LogicException('Unused school fixture method.');}
    public function canEditShared(int $userId, string $itemType, int $itemId):?bool{throw new \LogicException('Unused school fixture method.');}
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0):array{throw new \LogicException('Unused school fixture method.');}
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath):string{throw new \LogicException('Unused school fixture method.');}
    public function forgetShared(string $itemType, int $itemId):void{throw new \LogicException('Unused school fixture method.');}
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId):void{throw new \LogicException('Unused school fixture method.');}
}
