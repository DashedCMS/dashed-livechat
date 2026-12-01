<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Bewust zonder datum in de naam: migraties sorteren alfabetisch over alle
 * paden, en een naam met datum draaide voor create_chat_embeddings_table.
 *
 * Meerdere stukken tekst per record (chatbot-kennis v2). Bestaande rijen
 * krijgen chunk_index 0 en blijven werken zoals ze waren.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dashed__chat_embeddings')) {
            return;
        }

        // Elke stap los bewaakt: DDL op MySQL is niet transactioneel, dus een
        // run die halverwege stopte moet de volgende keer gewoon verder kunnen.
        if (! Schema::hasColumn('dashed__chat_embeddings', 'chunk_index')) {
            Schema::table('dashed__chat_embeddings', function (Blueprint $table) {
                $table->unsignedSmallInteger('chunk_index')->default(0)->after('embeddable_id');
            });
        }

        if (! Schema::hasColumn('dashed__chat_embeddings', 'content')) {
            Schema::table('dashed__chat_embeddings', function (Blueprint $table) {
                $table->text('content')->nullable()->after('content_hash');
            });
        }

        if (! Schema::hasIndex('dashed__chat_embeddings', 'chat_emb_chunk_unique')) {
            // Op installaties waar chat_emb_unique ontbrak kunnen dubbele rijen
            // staan; de nieuwste per record blijft, de rest is een kopie.
            $keep = DB::table('dashed__chat_embeddings')
                ->selectRaw('MAX(id) as id')
                ->groupBy('site_id', 'embeddable_type', 'embeddable_id', 'chunk_index');
            DB::table('dashed__chat_embeddings')
                ->whereNotIn('id', DB::query()->fromSub($keep, 'keep')->select('id'))
                ->delete();

            Schema::table('dashed__chat_embeddings', function (Blueprint $table) {
                $table->unique(['site_id', 'embeddable_type', 'embeddable_id', 'chunk_index'], 'chat_emb_chunk_unique');
            });
        }

        if (Schema::hasIndex('dashed__chat_embeddings', 'chat_emb_unique')) {
            Schema::table('dashed__chat_embeddings', function (Blueprint $table) {
                $table->dropUnique('chat_emb_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('dashed__chat_embeddings', 'chunk_index')) {
            return;
        }

        // Terug naar een rij per record: de extra stukken vallen weg.
        DB::table('dashed__chat_embeddings')->where('chunk_index', '>', 0)->delete();

        Schema::table('dashed__chat_embeddings', function (Blueprint $table) {
            $table->unique(['site_id', 'embeddable_type', 'embeddable_id'], 'chat_emb_unique');
        });
        Schema::table('dashed__chat_embeddings', function (Blueprint $table) {
            $table->dropUnique('chat_emb_chunk_unique');
            $table->dropColumn(['chunk_index', 'content']);
        });
    }
};
