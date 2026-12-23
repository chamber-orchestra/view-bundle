/* Chamber Orchestra ViewBundle, MIT license. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "view_json.h"
#include "Zend/zend_exceptions.h"
#include "ext/spl/spl_exceptions.h"

/* Earlier 8.5 headers lack the in_param_event guard. Decline before
 * fetching so PHP can read the cursor and still use native row encoding. */
#if PHP_VERSION_ID >= 80512 && __has_include("ext/pdo/php_pdo_driver.h") && !defined(VIEW_NO_PDO)
# include "ext/pdo/php_pdo_driver.h"
# define VIEW_WITH_PDO 1
#endif

typedef struct {
    zend_string *name;
    zend_string *key;
    uint32_t mask;
} row_field;

static uint32_t row_mask(zend_string *type)
{
    size_t len = ZSTR_LEN(type);
    const char *s = ZSTR_VAL(type);
    uint32_t mask = 0;
    if (len && *s == '?') {
        mask = MAY_BE_NULL;
        ++s;
        --len;
    }
    if (len == 3 && !memcmp(s, "int", 3)) {
        return mask | MAY_BE_LONG;
    }
    if (len == 6 && !memcmp(s, "string", 6)) {
        return mask | MAY_BE_STRING;
    }
    if (len == 4 && !memcmp(s, "bool", 4)) {
        return mask | MAY_BE_BOOL;
    }
    if (len == 5 && !memcmp(s, "float", 5)) {
        return mask | MAY_BE_DOUBLE;
    }
    return 0;
}

static bool prepare_fields(HashTable *schema, row_field *fields, uint32_t *count)
{
    zend_string *name;
    zval *type;
    ZEND_HASH_FOREACH_STR_KEY_VAL(schema, name, type) {
        if (!name || !ZSTR_LEN(name) || Z_TYPE_P(type) != IS_STRING) {
            return false;
        }
        uint32_t mask = row_mask(Z_STR_P(type));
        if (!mask) {
            return false;
        }
        zend_string *key = php_json_encode_string(ZSTR_VAL(name), ZSTR_LEN(name), VIEW_JSON_FLAGS);
        if (!key) {
            return false;
        }
        fields[(*count)++] = (row_field){name, key, mask};
    } ZEND_HASH_FOREACH_END();
    return true;
}

/* Never call user code while borrowing keys or row slots. Numeric positions
 * are enabled by the bundle only after checking ordered result metadata. */
PHP_FUNCTION(chamger_orchestra_view_try_rows)
{
    HashTable *rows, *schema;
    bool numeric, open, close;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_ARRAY_HT(rows)
        Z_PARAM_ARRAY_HT(schema)
        Z_PARAM_BOOL(numeric)
        Z_PARAM_BOOL(open)
        Z_PARAM_BOOL(close)
    ZEND_PARSE_PARAMETERS_END();

    if (!zend_hash_num_elements(rows) || !zend_hash_num_elements(schema)
        || zend_hash_num_elements(schema) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
        RETURN_NULL();
    }

    view_json_state saved = VIEW_JSON_STATE;
    view_clear_json_error();
    smart_str buf = {0};
    row_field fields[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    uint32_t count = 0;
    bool success = false;
    if (!prepare_fields(schema, fields, &count)) {
        goto done;
    }

    if (open) {
        smart_str_appends(&buf, "{\"data\":[");
    }
    zval *row;
    ZEND_HASH_FOREACH_VAL(rows, row) {
        if (Z_TYPE_P(row) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(row)) != count) {
            goto done;
        }
        HashTable *values = Z_ARRVAL_P(row);
        if (numeric && (!HT_IS_PACKED(values) || !HT_IS_WITHOUT_HOLES(values))) {
            goto done;
        }
        if (!open) {
            smart_str_appendc(&buf, ',');
        }
        open = false;
        bool empty = true;
        for (uint32_t i = 0; i < count; ++i) {
            const row_field *field = &fields[i];
            zval *value = numeric ? &values->arPacked[i] : zend_hash_find(values, field->name);
            if (!value || Z_TYPE_P(value) > IS_STRING || !(field->mask & (1u << Z_TYPE_P(value)))) {
                goto done;
            }
            if (Z_TYPE_P(value) == IS_NULL) {
                continue;
            }
            view_append_key(&buf, field->key, empty);
            empty = false;
            if (!view_append_scalar(&buf, value)) {
                goto done;
            }
        }
        if (empty) {
            smart_str_appends(&buf, "[]");
        } else {
            smart_str_appendc(&buf, '}');
        }
    } ZEND_HASH_FOREACH_END();
    if (close) {
        smart_str_appends(&buf, "]}");
    }
    success = VIEW_JSON_ERROR == PHP_JSON_ERROR_NONE;

done:
    VIEW_JSON_STATE = saved;
    for (uint32_t i = 0; i < count; ++i) {
        zend_string_release(fields[i].key);
    }
    if (!success) {
        smart_str_free(&buf);
        RETURN_NULL();
    }
    smart_str_0(&buf);
    RETURN_STR(buf.s);
}

/* All paths are validated before reading hits. They borrow their segments from
 * the argument array for this call only. Never invoke objects or callbacks. */
typedef enum { HIT_META, HIT_SOURCE, HIT_FIELDS, HIT_NESTED } hit_kind;
typedef struct {
    hit_kind kind;
    zend_string *key;
    HashTable *nested;
} hit_selector;

static bool search_path(HashTable *path, hit_selector *selector)
{
    uint32_t length = zend_hash_num_elements(path);
    if (!length || !zend_array_is_list(path)) {
        return false;
    }
    zval *part;
    ZEND_HASH_FOREACH_VAL(path, part) {
        if (Z_TYPE_P(part) != IS_STRING || !Z_STRLEN_P(part)) {
            return false;
        }
    } ZEND_HASH_FOREACH_END();
    zend_string *root = Z_STR_P(zend_hash_index_find(path, 0));
    if (length == 1) {
        selector->kind = HIT_META;
        selector->key = root;
        return zend_string_equals_literal(root, "_id") || zend_string_equals_literal(root, "_score");
    }
    selector->key = Z_STR_P(zend_hash_index_find(path, 1));
    if (zend_string_equals_literal(root, "fields")) {
        selector->kind = HIT_FIELDS;
        return length == 2;
    }
    selector->kind = length == 2 ? HIT_SOURCE : HIT_NESTED;
    selector->nested = path;
    return zend_string_equals_literal(root, "_source");
}

#include "elasticsearch_json.h"

PHP_FUNCTION(chamger_orchestra_view_try_elasticsearch)
{
    HashTable *hits, *schema, *paths;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ARRAY_HT(hits)
        Z_PARAM_ARRAY_HT(schema)
        Z_PARAM_ARRAY_HT(paths)
    ZEND_PARSE_PARAMETERS_END();

    uint32_t width = zend_hash_num_elements(schema);
    if (!zend_hash_num_elements(hits) || !zend_array_is_list(hits) || !width
        || width > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS || zend_hash_num_elements(paths) != width) {
        RETURN_NULL();
    }

    row_field fields[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    hit_selector selectors[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    smart_str buf = {0};
    uint32_t count = 0;
    bool success = false, first = true;
    view_json_state saved = VIEW_JSON_STATE;
    view_clear_json_error();
    if (!prepare_fields(schema, fields, &count)) {
        goto done;
    }
    for (uint32_t i = 0; i < count; ++i) {
        zval *path = zend_hash_find(paths, fields[i].name);
        if (!path || Z_TYPE_P(path) != IS_ARRAY || !search_path(Z_ARRVAL_P(path), &selectors[i])) {
            goto done;
        }
    }

    smart_str_appends(&buf, "{\"data\":[");
    zval *hit;
    ZEND_HASH_FOREACH_VAL(hits, hit) {
        if (Z_TYPE_P(hit) != IS_ARRAY) {
            goto done;
        }
        if (!first) {
            smart_str_appendc(&buf, ',');
        }
        first = false;
        bool empty = true;
        HashTable *document = Z_ARRVAL_P(hit);
        zval *source = zend_hash_str_find(document, ZEND_STRL("_source"));
        zval *stored = zend_hash_str_find(document, ZEND_STRL("fields"));
        for (uint32_t i = 0; i < count; ++i) {
            const row_field *field = &fields[i];
            const hit_selector *selector = &selectors[i];
            zval *value;
            if (selector->kind == HIT_META) {
                value = zend_hash_find(document, selector->key);
            } else {
                zval *parent = selector->kind == HIT_FIELDS ? stored : source;
                if (!parent || Z_TYPE_P(parent) == IS_NULL) {
                    value = NULL;
                } else {
                    if (Z_TYPE_P(parent) != IS_ARRAY) {
                        goto done;
                    }
                    value = zend_symtable_find(Z_ARRVAL_P(parent), selector->key);
                }
                if (selector->kind == HIT_NESTED) {
                    HashTable *path = selector->nested;
                    for (uint32_t j = 2; j < zend_hash_num_elements(path) && value && Z_TYPE_P(value) != IS_NULL; ++j) {
                        if (Z_TYPE_P(value) != IS_ARRAY) {
                            goto done;
                        }
                        zend_string *part = Z_STR_P(zend_hash_index_find(path, j));
                        value = zend_symtable_find(Z_ARRVAL_P(value), part);
                    }
                }
            }
            if (selector->kind == HIT_FIELDS && value && Z_TYPE_P(value) != IS_NULL) {
                if (Z_TYPE_P(value) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(value)) != 1
                    || !(value = zend_hash_index_find(Z_ARRVAL_P(value), 0))) {
                    goto done;
                }
            }
            if (!value || Z_TYPE_P(value) == IS_NULL) {
                if (!(field->mask & MAY_BE_NULL)) {
                    goto done;
                }
                continue;
            }
            if (Z_TYPE_P(value) > IS_STRING || !(field->mask & (1u << Z_TYPE_P(value)))) {
                goto done;
            }
            view_append_key(&buf, field->key, empty);
            empty = false;
            if (!view_append_scalar(&buf, value)) {
                goto done;
            }
        }
        if (empty) {
            smart_str_appends(&buf, "[]");
        } else {
            smart_str_appendc(&buf, '}');
        }
    } ZEND_HASH_FOREACH_END();
    smart_str_appends(&buf, "]}");
    success = VIEW_JSON_ERROR == PHP_JSON_ERROR_NONE;
done:
    VIEW_JSON_STATE = saved;
    for (uint32_t i = 0; i < count; ++i) {
        zend_string_release(fields[i].key);
    }
    if (!success) {
        smart_str_free(&buf);
        RETURN_NULL();
    }
    smart_str_0(&buf);
    RETURN_STR(buf.s);
}

#ifdef VIEW_WITH_PDO

/* PDO exposes the described aliases on pdo_stmt_t. If the driver
 * defers description, decline before fetching and use public metadata in PHP. */
static bool pdo_columns_match(const pdo_stmt_t *cursor, const row_field *fields, uint32_t count)
{
    if (cursor->column_count != (int32_t) count) {
        return false;
    }
    for (uint32_t i = 0; i < count; ++i) {
        zend_string *name = cursor->columns[i].name;
        if (!name || !zend_string_equals(name, fields[i].name)) {
            return false;
        }
    }
    return true;
}

/* Only decline before the first fetch. The statement is owned and closed by PHP.
 * Call public PDO methods and read the lazy row via its Zend dimension handler. */
PHP_FUNCTION(chamger_orchestra_view_try_pdo)
{
    zend_object *stmt;
    HashTable *schema;
    zend_long limit;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_OBJ(stmt)
        Z_PARAM_ARRAY_HT(schema)
        Z_PARAM_LONG(limit)
    ZEND_PARSE_PARAMETERS_END();

    if (stmt->ce->type != ZEND_INTERNAL_CLASS || !zend_string_equals_literal(stmt->ce->name, "PDOStatement")
        || limit < 1 || !zend_hash_num_elements(schema)
        || zend_hash_num_elements(schema) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
        RETURN_NULL();
    }

    const pdo_stmt_t *cursor = php_pdo_stmt_fetch_object(stmt);
    if (!cursor->executed || !cursor->columns || cursor->in_fetch || cursor->in_param_event
        || cursor->bound_columns) {
        RETURN_NULL();
    }
    row_field fields[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    uint32_t count = 0;
    smart_str buf = {0};
    bool success = false;
    view_json_state saved = VIEW_JSON_STATE;
    view_clear_json_error();
    bool prepared = prepare_fields(schema, fields, &count);
    VIEW_JSON_STATE = saved;
    if (!prepared) {
        goto done;
    }
    if (!pdo_columns_match(cursor, fields, count)) {
        zend_throw_exception(spl_ce_UnexpectedValueException, "Unexpected result columns or order.", 0);
        goto done;
    }
    zend_function *fetch = zend_hash_str_find_ptr(&stmt->ce->function_table, ZEND_STRL("fetch"));
    zend_function *error = zend_hash_str_find_ptr(&stmt->ce->function_table, ZEND_STRL("errorcode"));
    if (!fetch || !error) {
        goto done;
    }
    zval mode, row;
    ZVAL_LONG(&mode, PDO_FETCH_LAZY);
    smart_str_appends(&buf, "{\"data\":[");
    for (zend_long n = 0; ; ++n) {
        zend_call_known_instance_method_with_1_params(fetch, stmt, &row, &mode);
        if (EG(exception)) {
            zval_ptr_dtor(&row);
            goto done;
        }
        if (Z_TYPE(row) == IS_FALSE) {
            break;
        }
        if (n == limit) {
            zval_ptr_dtor(&row);
            zend_throw_exception(spl_ce_OverflowException, "Result exceeds the page limit.", 0);
            goto done;
        }
        if (Z_TYPE(row) != IS_OBJECT || !Z_OBJ_HT(row)->read_dimension
            || !zend_string_equals_literal(Z_OBJCE(row)->name, "PDORow")) {
            zval_ptr_dtor(&row);
            zend_throw_exception(spl_ce_UnexpectedValueException, "Expected a lazy PDO row.", 0);
            goto done;
        }
        if (n) {
            smart_str_appendc(&buf, ',');
        }
        bool empty = true;
        saved = VIEW_JSON_STATE;
        view_clear_json_error();
        for (uint32_t i = 0; i < count; ++i) {
            zval column, tmp;
            ZVAL_LONG(&column, i);
            ZVAL_UNDEF(&tmp);
            zval *v = Z_OBJ_HT(row)->read_dimension(Z_OBJ(row), &column, BP_VAR_R, &tmp);
            if (EG(exception) || !v || Z_TYPE_P(v) > IS_STRING || !(fields[i].mask & (1u << Z_TYPE_P(v)))) {
                zval_ptr_dtor(&tmp);
                if (!EG(exception)) {
                    zend_throw_exception(spl_ce_UnexpectedValueException, "Unexpected projected scalar type.", 0);
                }
                break;
            }
            if (Z_TYPE_P(v) != IS_NULL) {
                view_append_key(&buf, fields[i].key, empty);
                empty = false;
                if (!view_append_scalar(&buf, v) || VIEW_JSON_ERROR != PHP_JSON_ERROR_NONE) {
                    zval_ptr_dtor(&tmp);
                    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("jsonexception"));
                    zend_throw_exception(ce, "Cannot encode projected scalar.", VIEW_JSON_ERROR);
                    break;
                }
            }
            zval_ptr_dtor(&tmp);
        }
        VIEW_JSON_STATE = saved;
        zval_ptr_dtor(&row);
        if (EG(exception)) {
            goto done;
        }
        if (empty) {
            smart_str_appends(&buf, "[]");
        } else {
            smart_str_appendc(&buf, '}');
        }
    }
    zend_call_known_instance_method_with_0_params(error, stmt, &row);
    success = Z_TYPE(row) == IS_STRING && zend_string_equals_literal(Z_STR(row), "00000");
    zval_ptr_dtor(&row);
    if (!success && !EG(exception)) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to read the complete result.", 0);
    }

done:
    for (uint32_t i = 0; i < count; ++i) {
        zend_string_release(fields[i].key);
    }
    if (!success || EG(exception)) {
        smart_str_free(&buf);
        if (EG(exception)) {
            RETURN_THROWS();
        }
        RETURN_NULL();
    }
    smart_str_appends(&buf, "]}");
    smart_str_0(&buf);
    RETURN_STR(buf.s);
}
#else
PHP_FUNCTION(chamger_orchestra_view_try_pdo)
{
    RETURN_NULL();
}
#endif
