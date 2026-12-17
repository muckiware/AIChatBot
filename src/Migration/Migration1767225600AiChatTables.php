<?php declare(strict_types=1);

namespace AiChat\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Creates the eight plugin tables (prefix ai_chat_). No foreign keys to core tables:
 * CMS page, sales channel and language are stored as logical ids, orphans are
 * removed by the daily index refresh task.
 */
final class Migration1767225600AiChatTables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1767225600;
    }

    public function update(Connection $connection): void
    {
        $this->createDocument($connection);
        $this->createChunk($connection);
        $this->createDocumentFile($connection);
        $this->createSession($connection);
        $this->createMessage($connection);
        $this->createToolCall($connection);
        $this->createIndexRun($connection);
        $this->createRateLimit($connection);
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    private function createDocument(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_document` (
              `id` BINARY(16) NOT NULL,
              `sales_channel_id` BINARY(16) NOT NULL,
              `language_id` BINARY(16) NOT NULL,
              `source_type` VARCHAR(32) NOT NULL,
              `source_key` VARCHAR(64) NOT NULL,
              `title` VARCHAR(255) NOT NULL,
              `url` VARCHAR(2048) NULL,
              `content_hash` VARCHAR(64) NOT NULL,
              `embedding_model` VARCHAR(128) NULL,
              `embedding_dims` INT NULL,
              `status` VARCHAR(16) NOT NULL,
              `error` TEXT NULL,
              `indexed_at` DATETIME(3) NULL,
              `created_at` DATETIME(3) NOT NULL,
              `updated_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq.ai_chat_document.source` (`sales_channel_id`, `language_id`, `source_type`, `source_key`),
              KEY `idx.ai_chat_document.scope_status` (`sales_channel_id`, `language_id`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    private function createChunk(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_chunk` (
              `id` BINARY(16) NOT NULL,
              `document_id` BINARY(16) NOT NULL,
              `position` INT NOT NULL,
              `heading` VARCHAR(255) NULL,
              `content` MEDIUMTEXT NOT NULL,
              `token_estimate` INT NOT NULL,
              `vector` MEDIUMBLOB NULL,
              `created_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq.ai_chat_chunk.position` (`document_id`, `position`),
              KEY `idx.ai_chat_chunk.document` (`document_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    private function createDocumentFile(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_document_file` (
              `id` BINARY(16) NOT NULL,
              `sales_channel_id` BINARY(16) NOT NULL,
              `language_id` BINARY(16) NOT NULL,
              `document_id` BINARY(16) NOT NULL,
              `file_name` VARCHAR(255) NOT NULL,
              `storage_path` VARCHAR(512) NOT NULL,
              `mime` VARCHAR(64) NOT NULL,
              `size` BIGINT NOT NULL,
              `created_at` DATETIME(3) NOT NULL,
              `updated_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx.ai_chat_document_file.document` (`document_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    private function createSession(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_session` (
              `id` BINARY(16) NOT NULL,
              `sales_channel_id` BINARY(16) NOT NULL,
              `session_hash` VARCHAR(64) NOT NULL,
              `locale` VARCHAR(10) NULL,
              `prompt_tokens` INT NOT NULL DEFAULT 0,
              `completion_tokens` INT NOT NULL DEFAULT 0,
              `started_at` DATETIME(3) NOT NULL,
              `last_activity_at` DATETIME(3) NOT NULL,
              `created_at` DATETIME(3) NOT NULL,
              `updated_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq.ai_chat_session.hash` (`session_hash`),
              KEY `idx.ai_chat_session.activity` (`sales_channel_id`, `last_activity_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    private function createMessage(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_message` (
              `id` BINARY(16) NOT NULL,
              `session_id` BINARY(16) NOT NULL,
              `role` VARCHAR(16) NOT NULL,
              `content` MEDIUMTEXT NULL,
              `tool_name` VARCHAR(64) NULL,
              `created_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx.ai_chat_message.session` (`session_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    private function createToolCall(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_tool_call` (
              `id` BINARY(16) NOT NULL,
              `session_id` BINARY(16) NOT NULL,
              `message_id` BINARY(16) NULL,
              `tool` VARCHAR(64) NOT NULL,
              `arguments` JSON NULL,
              `result_count` INT NULL,
              `duration_ms` INT NOT NULL DEFAULT 0,
              `status` VARCHAR(16) NOT NULL,
              `created_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx.ai_chat_tool_call.session` (`session_id`, `created_at`),
              KEY `idx.ai_chat_tool_call.tool` (`tool`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    private function createIndexRun(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_index_run` (
              `id` BINARY(16) NOT NULL,
              `trigger_type` VARCHAR(16) NOT NULL,
              `started_at` DATETIME(3) NOT NULL,
              `finished_at` DATETIME(3) NULL,
              `processed` INT NOT NULL DEFAULT 0,
              `failed` INT NOT NULL DEFAULT 0,
              `created_at` DATETIME(3) NOT NULL,
              `updated_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx.ai_chat_index_run.started` (`started_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    private function createRateLimit(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ai_chat_rate_limit` (
              `bucket_key` VARCHAR(64) NOT NULL,
              `window_start` DATETIME(3) NOT NULL,
              `count` INT NOT NULL DEFAULT 0,
              `updated_at` DATETIME(3) NOT NULL,
              PRIMARY KEY (`bucket_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }
}
