<?php

namespace App\Enums;

enum ActivityType: string
{
    case Created = 'created';
    case Updated = 'updated';
    case StageChanged = 'stage_changed';
    case Note = 'note';
    case TaskCreated = 'task_created';
    case TaskCompleted = 'task_completed';

    /**
     * A Lucide/Flux icon name for the timeline.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Created => 'plus',
            self::Updated => 'pencil',
            self::StageChanged => 'arrow-right',
            self::Note => 'chat-bubble-left',
            self::TaskCreated => 'clipboard-document-list',
            self::TaskCompleted => 'check',
        };
    }
}
