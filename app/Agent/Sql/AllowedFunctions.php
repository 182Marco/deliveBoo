<?php

namespace App\Agent\Sql;

/**
 * The functions of pg_catalog a statement of the agent may call (by name; any volatile function is refused anyway, and so is
 * everything else). Reading, aggregating, formatting: no settings, no files, no locks, no sleeping, no catalog lookups.
 * Adding a name here is a security decision: it is covered by AgentSqlGuardTest.
 */
final class AllowedFunctions
{
    public const CATALOG = [
        // aggregates
        'count', 'sum', 'avg', 'min', 'max', 'stddev', 'stddev_pop', 'stddev_samp', 'variance', 'var_pop', 'var_samp', 'corr', 'covar_pop', 'covar_samp',
        'regr_slope', 'regr_intercept', 'regr_r2', 'string_agg', 'array_agg', 'bool_and', 'bool_or', 'every', 'jsonb_agg', 'json_agg', 'jsonb_object_agg',
        'percentile_cont', 'percentile_disc', 'mode', 'bit_and', 'bit_or',
        // window
        'row_number', 'rank', 'dense_rank', 'percent_rank', 'cume_dist', 'ntile', 'lag', 'lead', 'first_value', 'last_value', 'nth_value',
        // numbers
        'abs', 'ceil', 'ceiling', 'floor', 'round', 'trunc', 'sign', 'sqrt', 'power', 'exp', 'ln', 'log', 'log10', 'mod', 'div',
        // text
        'lower', 'upper', 'initcap', 'length', 'char_length', 'character_length', 'octet_length', 'substr', 'substring', 'left', 'right', 'position', 'strpos', 'replace',
        'trim', 'btrim', 'ltrim', 'rtrim', 'lpad', 'rpad', 'concat', 'concat_ws', 'split_part', 'regexp_replace', 'regexp_match', 'regexp_matches',
        'regexp_split_to_array', 'regexp_split_to_table', 'starts_with', 'format', 'repeat', 'reverse', 'translate', 'to_char', 'to_number', 'to_date',
        'to_timestamp', 'ascii', 'chr',
        // dates
        'date_trunc', 'date_part', 'extract', 'age', 'make_date', 'make_interval', 'make_time', 'make_timestamp', 'now', 'timezone', 'justify_days', 'justify_hours',
        'justify_interval', 'isfinite', 'date_bin',
        // arrays and sets
        'unnest', 'array_length', 'cardinality', 'array_to_string', 'string_to_array', 'array_position', 'array_cat', 'array_append', 'array_remove', 'array_dims',
        'generate_series', 'generate_subscripts', 'array_lower', 'array_upper',
        // json (reading)
        'jsonb_extract_path', 'jsonb_extract_path_text', 'jsonb_array_elements', 'jsonb_array_elements_text', 'jsonb_each', 'jsonb_each_text', 'jsonb_object_keys',
        'jsonb_array_length', 'jsonb_typeof', 'jsonb_build_object', 'jsonb_build_array', 'to_jsonb', 'json_extract_path', 'json_extract_path_text', 'json_array_elements',
        'json_array_length', 'jsonb_path_query', 'jsonb_path_exists',
        // building json from rows (stable, no side effects: the row can only contain what the views already give)
        'row_to_json', 'to_json', 'json_build_object', 'json_build_array', 'json_object_agg',
        // casts (the function behind `x::type`)
        'bool', 'int2', 'int4', 'int8', 'float4', 'float8', 'numeric', 'text', 'varchar', 'bpchar', 'date', 'time', 'timestamp', 'timestamptz', 'interval', 'jsonb', 'json',
        'timetz', 'name',
    ];

    /** functions of the schema `agent` that a statement may call directly */
    public const AGENT = ['open_at', 'season_ok', 'promotion_state'];

    /** types of pg_catalog that give access to the catalog or to internals: never as a cast target */
    public const FORBIDDEN_TYPES = [
        'regclass', 'regproc', 'regprocedure', 'regoper', 'regoperator', 'regtype', 'regconfig', 'regdictionary', 'regnamespace', 'regrole', 'regcollation',
        'oid', 'xid', 'xid8', 'cid', 'tid', 'pg_lsn', 'pg_snapshot', 'txid_snapshot', 'pg_node_tree', 'pg_ndistinct', 'pg_dependencies', 'pg_mcv_list',
        'internal',
    ];
}
