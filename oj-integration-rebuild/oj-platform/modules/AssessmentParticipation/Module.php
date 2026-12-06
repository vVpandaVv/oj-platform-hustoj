<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation;
use CodingPanda\OjPlatform\Kernel\Module\{Module as ModuleContract,ModuleDefinition,ModuleId,ModuleType};
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\SchemaTableDefinition;

final class Module implements ModuleContract
{
    public function __construct(private readonly DefinitionRegistry $schemas,private readonly array $configuration){}
    public function definition():ModuleDefinition{return new ModuleDefinition(new ModuleId('assessment_participation'),ModuleType::Optional,['auth','platform_db','settings']);}
    public function register():void{foreach($this->configuration as$row){$this->schemas->register(SchemaTableDefinition::fromArray($row));}}
    public function connect():void{}
}
