<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The production SQLite file holds this app's only copy of its data, so the deploy copies it with writes stopped
 * (EA-7, O-02). The copy uses SQLite's online backup API (consistent even with writers active), is named with its
 * time so two in one day never overwrite each other, and keeps the newest N files.
 */
class BackupSqliteDatabaseTest extends TestCase
{
    public function test_it_copies_a_file_database_and_prunes_old_copies(): void
    {
        $dir = sys_get_temp_dir().'/notify-backup-'.uniqid();
        mkdir($dir);
        $backups = $dir.'/backups';
        mkdir($backups);
        $db = $dir.'/database.sqlite';

        $source = new \SQLite3($db);
        $source->exec('create table t (id integer primary key, name text)');
        $source->exec("insert into t (name) values ('kept')");
        $source->close();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        $this->app->useStoragePath($dir);

        foreach (['2020-01-01', '2020-01-02', '2020-01-03'] as $day) {
            touch($backups."/notify-{$day}.sqlite");
        }

        $this->artisan('notify:backup-database', ['--keep' => 2])
            ->expectsOutputToContain('Backup written to')
            ->assertSuccessful();

        $made = array_values(array_filter(glob($backups.'/notify-*.sqlite') ?: [], fn ($f) => ! str_contains($f, '2020-')));
        $this->assertCount(1, $made);
        $today = $made[0];
        $this->assertMatchesRegularExpression('/notify-\d{4}-\d{2}-\d{2}_\d{6}\.sqlite$/', $today);

        $copy = new \SQLite3($today, SQLITE3_OPEN_READONLY);
        $this->assertSame('kept', $copy->querySingle('select name from t'));
        $copy->close();

        $remaining = array_map('basename', glob($backups.'/notify-*.sqlite') ?: []);
        sort($remaining);
        $this->assertSame(['notify-2020-01-03.sqlite', basename($today)], $remaining);
    }

    public function test_it_does_nothing_for_an_in_memory_database(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        $this->artisan('notify:backup-database')
            ->expectsOutputToContain('nothing to back up')
            ->assertSuccessful();
    }
}
