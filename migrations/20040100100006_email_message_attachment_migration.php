<?php

declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class EmailMessageAttachmentMigration extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('email_message_attachment')
            ->addLinkedColumn('email_message_id', $this->addTablePrefix('email_message'), 'id', ['null' => false, 'signed' => false], ['delete' => 'CASCADE'])
            ->addLinkedColumn('stored_file_id', $this->addTablePrefix('stored_file'), 'id', ['null' => false, 'signed' => false])
            ->addColumn('filename', 'string')
            ->addColumn('mime_type', 'string')
            ->addColumn('size', 'integer')
            ->addColumn('date_added', 'datetime')
            ->create();
    }
}
