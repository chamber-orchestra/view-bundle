/* Chamber Orchestra ViewBundle, MIT license.
 * Private implementation included by rows.c to share its checked schema.
 * Accept a bounded subset of JSON. Any unsupported shape or syntax error
 * discards the entire buffer and hands the original document back to PHP. */
#ifndef CHAMGER_ELASTICSEARCH_JSON_H
#define CHAMGER_ELASTICSEARCH_JSON_H
#include "ext/standard/html.h"

#define ES_NODES 256
#define ES_DEPTH 32

typedef enum { ES_IGNORE, ES_OBJECT, ES_LIST, ES_VALUE, ES_SINGLE, ES_FALSE, ES_ZERO, ES_NULL, ES_SORT } es_kind;
typedef struct es_node {
    const char *key;
    size_t length;
    struct es_node *child, *next;
    es_kind kind;
    uint32_t slot;
    bool seen;
} es_node;

typedef struct {
    const char *data;
    size_t len;
} es_slice;

typedef struct {
    const char *start, *p, *end, *list;
    size_t list_len;
    es_node *nodes, row, lookahead;
    zend_long limit, hits;
    bool reverse;
    es_slice sort, first, last, extra;
    zval index;
    uint32_t used, fixed, count, capacity;
    row_field *fields;
    zval *values;
    smart_str output;
} es_reader;

static es_node *es_child(es_node *parent, const char *key, size_t len)
{
    for (es_node *node = parent->child; node; node = node->next) {
        if (node->length == len && !memcmp(node->key, key, len)) {
            return node;
        }
    }
    return NULL;
}

static es_node *es_add(es_reader *r, es_node *parent, const char *key, size_t len, es_kind kind)
{
    es_node *node = &r->nodes[r->used++];
    *node = (es_node){.key = key, .length = len, .kind = kind, .next = parent->child};
    parent->child = node;
    return node;
}

/* Only watched keys need duplicate detection. For those, defer to PHP's
 * last-key-wins semantics. Never interpret dotted names as path separators. */
static bool es_plan(es_reader *r, HashTable *paths)
{
    es_node *root = &r->nodes[r->used++];
    root->kind = r->row.kind = ES_OBJECT;
    es_node *hits = es_add(r, root, ZEND_STRL("hits"), ES_OBJECT);
    es_add(r, hits, ZEND_STRL("hits"), ES_LIST);
    es_add(r, root, ZEND_STRL("timed_out"), ES_FALSE);
    es_add(r, root, ZEND_STRL("error"), ES_NULL);
    es_node *shards = es_add(r, root, ZEND_STRL("_shards"), ES_OBJECT);
    es_add(r, shards, ZEND_STRL("failed"), ES_ZERO);
    if (r->limit) {
        es_add(r, root, ZEND_STRL("terminated_early"), ES_FALSE);
    }
    r->fixed = r->used;
    if (r->limit) {
        /* Lookahead needs the raw sort tuple but never projects a field. */
        r->lookahead.child = es_add(r, &r->row, ZEND_STRL("sort"), ES_SORT);
    }
    for (uint32_t i = 0; i < r->count; ++i) {
        zval *path = zend_hash_find(paths, r->fields[i].name);
        hit_selector selector;
        if (!path || Z_TYPE_P(path) != IS_ARRAY || !search_path(Z_ARRVAL_P(path), &selector)) {
            return false;
        }
        es_node *parent = &r->row;
        zval *part;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(path), part) {
            if (parent->kind != ES_OBJECT || r->used == r->capacity) {
                return false;
            }
            es_node *node = es_child(parent, Z_STRVAL_P(part), Z_STRLEN_P(part));
            parent = node ? node : es_add(r, parent, Z_STRVAL_P(part), Z_STRLEN_P(part), ES_OBJECT);
        } ZEND_HASH_FOREACH_END();
        if (parent->child || parent->kind != ES_OBJECT) {
            return false;
        }
        parent->kind = selector.kind == HIT_FIELDS ? ES_SINGLE : ES_VALUE;
        parent->slot = i;
    }
    return true;
}

static inline void es_ws(es_reader *r)
{
    while (r->p < r->end && (*r->p == ' ' || *r->p == '\t' || *r->p == '\r' || *r->p == '\n')) {
        ++r->p;
    }
}

static inline bool es_take(es_reader *r, char c)
{
    if (r->p == r->end || *r->p != c) {
        return false;
    }
    ++r->p;
    return true;
}

static bool es_literal(es_reader *r, const char *s, size_t len)
{
    if ((size_t)(r->end - r->p) < len || memcmp(r->p, s, len)) {
        return false;
    }
    r->p += len;
    return true;
}

/* The opening quote was consumed. Validate UTF-8 even in discarded values.
 * Delegate escaped string tokens (including surrogate pairs) to ext/json.
 * Escaped keys fall back so a watched key can never be disguised. */
static bool es_string(es_reader *r, zval *out, bool key)
{
    const char *start = r->p;
    bool escaped = false;
    while (r->p < r->end) {
        unsigned char c = (unsigned char)*r->p++;
        if (c == '"') {
            if (escaped) {
                zend_string *token = zend_string_init(start - 1, r->p - start + 1, false);
                bool ok = out ? php_json_decode(out, ZSTR_VAL(token), ZSTR_LEN(token), true, 2) == SUCCESS
                              : php_json_validate_ex(ZSTR_VAL(token), ZSTR_LEN(token), 0, 2);
                zend_string_release(token);
                return ok;
            }
            if (out) {
                ZVAL_STRINGL(out, start, r->p - start - 1);
            }
            return true;
        }
        if (c < 0x20) {
            return false;
        }
        if (c == '\\') {
            if (key || r->p == r->end) {
                return false;
            }
            escaped = true;
            ++r->p;
        } else if (c >= 0x80) {
            size_t offset = 0;
            zend_result status;
            --r->p;
            php_next_utf8_char((const unsigned char *)r->p, r->end - r->p, &offset, &status);
            if (status != SUCCESS || !offset) {
                return false;
            }
            r->p += offset;
        }
    }
    return false;
}

static inline bool es_digits(es_reader *r)
{
    const char *start = r->p;
    while (r->p < r->end && *r->p >= '0' && *r->p <= '9') {
        ++r->p;
    }
    return r->p != start;
}

static bool es_number(es_reader *r, zval *out)
{
    const char *start = r->p;
    es_take(r, '-');
    if (!es_take(r, '0') && !es_digits(r)) {
        return false;
    }
    if (es_take(r, '.') && !es_digits(r)) {
        return false;
    }
    if (es_take(r, 'e') || es_take(r, 'E')) {
        if (!es_take(r, '+')) {
            es_take(r, '-');
        }
        if (!es_digits(r)) {
            return false;
        }
    }
    if (out) {
        zend_long integer;
        double decimal;
        int type = is_numeric_string(start, r->p - start, &integer, &decimal, false);
        if (type == IS_LONG) {
            ZVAL_LONG(out, integer);
        } else if (type == IS_DOUBLE && zend_finite(decimal)) {
            ZVAL_DOUBLE(out, decimal);
        } else {
            return false;
        }
    }
    return true;
}

static bool es_read(es_reader *r, es_node *node, unsigned depth);

static bool es_object(es_reader *r, es_node *node, unsigned depth)
{
    es_ws(r);
    if (es_take(r, '}')) {
        return true;
    }
    do {
        es_ws(r);
        if (!es_take(r, '"')) {
            return false;
        }
        const char *key = r->p;
        if (!es_string(r, NULL, true)) {
            return false;
        }
        es_node *child = node ? es_child(node, key, r->p - key - 1) : NULL;
        if (child) {
            if (child->seen) {
                return false;
            }
            child->seen = true;
        }
        es_ws(r);
        if (!es_take(r, ':') || !es_read(r, child, depth + 1)) {
            return false;
        }
        es_ws(r);
    } while (es_take(r, ','));
    return es_take(r, '}');
}

static void es_clear_row(es_reader *r)
{
    for (uint32_t i = 0; i < r->count; ++i) {
        zval_ptr_dtor(&r->values[i]);
        ZVAL_UNDEF(&r->values[i]);
    }
}

static bool es_write_row(es_reader *r)
{
    bool empty = true;
    for (uint32_t i = 0; i < r->count; ++i) {
        zval *value = &r->values[i];
        row_field *field = &r->fields[i];
        if (Z_ISUNDEF_P(value) || Z_TYPE_P(value) == IS_NULL) {
            if (!(field->mask & MAY_BE_NULL)) {
                return false;
            }
            continue;
        }
        if (!(field->mask & (1u << Z_TYPE_P(value)))) {
            return false;
        }
        view_append_key(&r->output, field->key, empty);
        empty = false;
        if (!view_append_scalar(&r->output, value)) {
            return false;
        }
    }
    if (empty) {
        smart_str_appends(&r->output, "[]");
    } else {
        smart_str_appendc(&r->output, '}');
    }
    return true;
}

/* Reverse each projected row as it is written, then reverse the data
 * range once. No input is mutated and no second output buffer is needed. */
static void es_reverse_bytes(char *s, size_t len)
{
    for (size_t i = 0; i < len / 2; ++i) {
        char c = s[i];
        s[i] = s[len - 1 - i];
        s[len - 1 - i] = c;
    }
}

static bool es_list(es_reader *r, bool hits, unsigned depth)
{
    es_ws(r);
    if (es_take(r, ']')) {
        return true;
    }
    for (;;) {
        if (hits) {
            if (r->limit && r->hits > r->limit) {
                return false;
            }
            bool extra = r->limit && r->hits == r->limit;
            for (uint32_t i = r->fixed; i < r->used; ++i) {
                r->nodes[i].seen = false;
            }
            es_ws(r);
            const char *begin = r->p;
            r->sort = (es_slice){0};
            if (!es_take(r, '{') || !es_object(r, extra ? &r->lookahead : &r->row, depth + 1)) {
                return false;
            }
            if (extra) {
                r->extra = r->sort;
            } else {
                if (r->hits) {
                    smart_str_appendc(&r->output, ',');
                } else {
                    r->first = r->sort;
                }
                r->last = r->sort;
                size_t pos = ZSTR_LEN(r->output.s);
                if (!es_write_row(r)) {
                    return false;
                }
                if (r->reverse) {
                    es_reverse_bytes(ZSTR_VAL(r->output.s) + pos, ZSTR_LEN(r->output.s) - pos);
                }
                es_clear_row(r);
            }
            if (!Z_ISUNDEF(r->index)) {
                add_next_index_long(&r->index, begin - r->start);
                add_next_index_long(&r->index, r->p - begin);
            }
            ++r->hits;
        } else if (!es_read(r, NULL, depth + 1)) {
            return false;
        }
        es_ws(r);
        if (!es_take(r, ',')) {
            return es_take(r, ']');
        }
    }
}

static bool es_sort(es_reader *r, unsigned depth)
{
    const char *begin = r->p;
    if (!es_take(r, '[')) {
        return false;
    }
    do {
        es_ws(r);
        if (r->p == r->end || *r->p == '{' || *r->p == '[' || !es_read(r, NULL, depth + 1)) {
            return false;
        }
        es_ws(r);
    } while (es_take(r, ','));
    if (!es_take(r, ']')) {
        return false;
    }
    /* Keep the exact token, including unsigned_long values above PHP_INT_MAX. */
    r->sort = (es_slice){begin, r->p - begin};
    return true;
}

static bool es_read(es_reader *r, es_node *node, unsigned depth)
{
    es_ws(r);
    if (depth > ES_DEPTH || r->p == r->end) {
        return false;
    }
    es_kind kind = node ? node->kind : ES_IGNORE;
    if (kind == ES_SORT) {
        return es_sort(r, depth);
    }
    if (kind == ES_LIST) {
        r->list = r->p;
        if (!es_take(r, '[') || !es_list(r, true, depth)) {
            return false;
        }
        r->list_len = r->p - r->list;
        return true;
    }
    if (*r->p == 'n') {
        return es_literal(r, ZEND_STRL("null"));
    }
    if (kind == ES_NULL) {
        return false;
    }
    if (kind == ES_FALSE) {
        return es_literal(r, ZEND_STRL("false"));
    }
    if (kind == ES_ZERO) {
        return es_take(r, '0');
    }
    if (kind == ES_SINGLE) {
        es_node scalar = {.kind = ES_VALUE, .slot = node->slot};
        if (!es_take(r, '[') || !es_read(r, &scalar, depth + 1)) {
            return false;
        }
        es_ws(r);
        return es_take(r, ']');
    }
    if (kind == ES_OBJECT) {
        return es_take(r, '{') && es_object(r, node, depth);
    }
    zval *out = node ? &r->values[node->slot] : NULL;
    switch (*r->p) {
        case '{':
            ++r->p;
            return !out && es_object(r, NULL, depth);
        case '[':
            ++r->p;
            return !out && es_list(r, false, depth);
        case '"':
            ++r->p;
            return es_string(r, out, false);
        case 't':
        case 'f': {
            bool truth = *r->p == 't';
            if (out) {
                ZVAL_BOOL(out, truth);
            }
            return truth ? es_literal(r, ZEND_STRL("true")) : es_literal(r, ZEND_STRL("false"));
        }
        default:
            return es_number(r, out);
    }
}

static void es_append_slice(zval *result, es_slice slice)
{
    if (slice.data) {
        add_next_index_stringl(result, slice.data, slice.len);
    } else {
        add_next_index_null(result);
    }
}

static void es_project(zval *return_value, zend_string *raw, HashTable *schema, HashTable *paths,
                       bool index_hits, zend_long limit, bool reverse)
{
    uint32_t width = zend_hash_num_elements(schema);
    if (!width || width > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS || zend_hash_num_elements(paths) != width) {
        RETURN_NULL();
    }
    view_json_state saved = VIEW_JSON_STATE;
    view_clear_json_error();
    es_reader reader = {0}, *r = &reader;
    r->start = r->p = ZSTR_VAL(raw);
    r->limit = limit;
    r->reverse = reverse;
    /* Seven base nodes, two additional page nodes and at most one per segment. */
    r->capacity = limit ? 9 : 7;
    zval *path;
    ZEND_HASH_FOREACH_VAL(paths, path) {
        if (Z_TYPE_P(path) == IS_ARRAY) {
            r->capacity += MIN(ES_NODES - r->capacity, zend_hash_num_elements(Z_ARRVAL_P(path)));
        }
    } ZEND_HASH_FOREACH_END();
    r->nodes = ecalloc(r->capacity, sizeof(es_node));
    r->fields = safe_emalloc(width, sizeof(row_field), 0);
    r->values = ecalloc(width, sizeof(zval));
    if (index_hits) {
        array_init(&r->index);
    }
    r->end = r->p + ZSTR_LEN(raw);
    smart_str_appends(&r->output, "{\"data\":[");
    size_t body_start = ZSTR_LEN(r->output.s);
    if (prepare_fields(schema, r->fields, &r->count) && es_plan(r, paths)
        && es_read(r, &r->nodes[0], 1) && r->list && VIEW_JSON_ERROR == PHP_JSON_ERROR_NONE) {
        es_ws(r);
        if (r->p == r->end) {
            if (reverse) {
                es_reverse_bytes(ZSTR_VAL(r->output.s) + body_start, ZSTR_LEN(r->output.s) - body_start);
            }
            smart_str_appends(&r->output, "]}");
            smart_str_0(&r->output);
            array_init_size(return_value, limit ? 7 : (index_hits ? 4 : 3));
            add_next_index_str(return_value, r->output.s);
            r->output.s = NULL;
            add_next_index_long(return_value, r->list - ZSTR_VAL(raw));
            add_next_index_long(return_value, r->list_len);
            if (index_hits) {
                add_next_index_zval(return_value, &r->index);
                ZVAL_UNDEF(&r->index);
            }
            if (limit) {
                es_append_slice(return_value, r->first);
                es_append_slice(return_value, r->last);
                es_append_slice(return_value, r->extra);
            }
        }
    }
    VIEW_JSON_STATE = saved;
    es_clear_row(r);
    for (uint32_t i = 0; i < r->count; ++i) {
        zend_string_release(r->fields[i].key);
    }
    smart_str_free(&r->output);
    zval_ptr_dtor(&r->index);
    efree(r->nodes);
    efree(r->fields);
    efree(r->values);
}

PHP_FUNCTION(chamger_orchestra_view_try_elasticsearch_json)
{
    zend_string *raw;
    HashTable *schema, *paths;
    bool index_hits = false;
    ZEND_PARSE_PARAMETERS_START(3, 4)
        Z_PARAM_STR(raw)
        Z_PARAM_ARRAY_HT(schema)
        Z_PARAM_ARRAY_HT(paths)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(index_hits)
    ZEND_PARSE_PARAMETERS_END();
    es_project(return_value, raw, schema, paths, index_hits, 0, false);
}

PHP_FUNCTION(chamger_orchestra_view_try_elasticsearch_page)
{
    zend_string *raw;
    HashTable *schema, *paths;
    zend_long limit;
    bool reverse;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_STR(raw)
        Z_PARAM_ARRAY_HT(schema)
        Z_PARAM_ARRAY_HT(paths)
        Z_PARAM_LONG(limit)
        Z_PARAM_BOOL(reverse)
    ZEND_PARSE_PARAMETERS_END();
    if (limit < 1) {
        RETURN_NULL();
    }
    es_project(return_value, raw, schema, paths, true, limit, reverse);
}
#endif
