<?php

use Illuminate\Support\Facades\DB;

/**
 * HB-G205: a job dispatched inside a transaction is queued only once the
 * transaction commits, and never if it rolls back. Tests run the sync queue,
 * so this pushes onto the production `database` connection explicitly.
 */
test('a job dispatched inside a transaction is queued only after commit', function () {
    DB::transaction(function () {
        dispatch(fn () => null)->onConnection('database');

        expect(DB::table('jobs')->count())->toBe(0);
    });

    expect(DB::table('jobs')->count())->toBe(1);
});

test('a job dispatched inside a rolled-back transaction is never queued', function () {
    try {
        DB::transaction(function () {
            dispatch(fn () => null)->onConnection('database');

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('jobs')->count())->toBe(0);
});
