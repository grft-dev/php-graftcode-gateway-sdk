#pragma once

#include <stddef.h>
#include <stdint.h>

#if defined(_WIN32)
#  if defined(GG_BUILDING_LIBRARY)
#    define GG_API __declspec(dllexport)
#  else
#    define GG_API __declspec(dllimport)
#  endif
#  define GG_CALL __cdecl
#elif defined(__GNUC__) || defined(__clang__)
#  define GG_API __attribute__((visibility("default")))
#  define GG_CALL
#else
#  define GG_API
#  define GG_CALL
#endif

#ifdef __cplusplus
extern "C" {
#endif

/*
 * Version of this C API, returned by gg_api_version(). Language SDKs check it when they load
 * the library and refuse a library with another version. Raised on every incompatible change.
 * 2: gg_mcp_handle takes a byte body and fills a gg_mcp_response; gg_byte_buffer has len.
 */
#define GG_API_VERSION 2

typedef int32_t gg_status;
enum {
	GG_STATUS_OK = 0,
	GG_STATUS_INVALID_ARGUMENT = 1,
	GG_STATUS_ALREADY_STARTED = 2,
	GG_STATUS_NOT_STARTED = 3,
	GG_STATUS_INTERNAL_ERROR = 4,
	/* GG stopped during startup after gg_start returned OK (for example a module that fails to load); gg_last_error() has the cause. */
	GG_STATUS_START_FAILED = 5
};

typedef struct gg_byte_buffer {
	uint8_t* data;
	size_t len;
} gg_byte_buffer;

/*
 * The result of gg_mcp_handle(). Each buffer is allocated by GG (data null and len 0 when empty)
 * and none is NUL-terminated. Release the whole struct with gg_mcp_response_free().
 */
typedef struct gg_mcp_response {
	int32_t status;                   /* HTTP status: 200, 202, 403, 404 (--mcp=0) or 500 */
	gg_byte_buffer body;              /* UTF-8 JSON-RPC response; empty for 202 and 403 */
	gg_byte_buffer session_id;        /* Mcp-Session-Id header value; may be empty */
	gg_byte_buffer protocol_version;  /* MCP-Protocol-Version header value */
} gg_mcp_response;

/* Callback dispatch modes, see gg_set_callback_dispatch_mode(). */
enum {
	/* Default: the callback runs directly on the GG worker thread that issues the command. */
	GG_CALLBACK_DISPATCH_DIRECT = 0,
	/*
	 * Thread-affine: commands are queued and the callback runs on the thread that calls
	 * gg_wait(), gg_poll() or gg_mcp_handle(). Hosts that cannot execute code on foreign
	 * threads (for example PHP) must select this mode before gg_start().
	 */
	GG_CALLBACK_DISPATCH_QUEUED = 1
};

/*
 * Invoked when GG sends a command to the hosted runtime in SDK mode.
 * On success, return GG_STATUS_OK. A response is optional: leave
 * response_out->data null and response_out->len 0 when there are no bytes.
 * The request bytes belong to GG and are valid only during the call: do not modify them.
 * The JVM adapter uses that form for a null or empty byte array.
 * When response_out->data is non-null, allocate it with malloc. GG takes
 * ownership and frees it with free(), including when len is 0.
 * A null data pointer with a non-zero len is an error.
 * On failure, return a non-OK status and leave response_out untouched. The host
 * keeps ownership of any pointer it wrote there. Optionally describe the error
 * with gg_set_callback_error() (safe from any thread) or gg_report_error().
 */
typedef gg_status(GG_CALL* gg_send_command_callback)(
	gg_byte_buffer request,
	gg_byte_buffer* response_out,
	void* user_data);

/* Returns GG_API_VERSION of the loaded library. */
GG_API int32_t GG_CALL gg_api_version(void);

/*
 * Starts the process-wide GG singleton on a native worker thread.
 * args_json_utf8 must be a UTF-8 JSON array of strings and must not include
 * argv[0], for example: ["module.dll", "--port", "8888"].
 * An invalid --paymentConfig (also --paymentConfig=value, an empty value or no value at all) returns GG_STATUS_INVALID_ARGUMENT before the
 * worker starts; gg_last_error() names the source (path, environment variable or "inline") and the field,
 * never the config content. Nothing is consumed then, so gg_start may be called again with a corrected config.
 * Other startup errors happen on the worker after OK: see gg_wait() and gg_mcp_handle().
 */
GG_API gg_status GG_CALL gg_start(const char* args_json_utf8);

/* Requests shutdown. The call is idempotent after a successful gg_start. */
GG_API gg_status GG_CALL gg_stop(void);

/*
 * Waits for GG to terminate and writes its process-style exit code.
 * The function may be called more than once after a successful gg_start.
 */
GG_API gg_status GG_CALL gg_wait(int32_t* exit_code);

/*
 * Registers the host callback used by SDK builds instead of native Hypertube DLLs.
 * Pass null to clear the callback.
 */
GG_API gg_status GG_CALL gg_set_send_command_callback(
	gg_send_command_callback callback,
	void* user_data);

/* Clears the registered send-command callback. */
GG_API gg_status GG_CALL gg_clear_send_command_callback(void);

/*
 * Returns a UTF-8 description of the last API error on the calling thread.
 * The pointer remains valid until the next GG API call on that thread
 * (gg_mcp_response_free() does not change it).
 */
GG_API const char* GG_CALL gg_last_error(void);

/*
 * Records an API error for the calling thread and returns the provided status.
 * Intended for language bindings validating arguments before calling gg_*.
 */
GG_API gg_status GG_CALL gg_report_error(gg_status status, const char* message);

/*
 * Sets the error message for the send-command callback that is currently running.
 * Send-command callbacks are not re-entrant, so this message belongs to that
 * invocation alone.
 * This can be called from a different thread than the GG worker (for example
 * koffi/Node.js). Call it before returning a non-OK status from the callback.
 */
GG_API gg_status GG_CALL gg_set_callback_error(const char* message);

/*
 * Selects how send-command callbacks are dispatched (GG_CALLBACK_DISPATCH_*).
 * The default is GG_CALLBACK_DISPATCH_DIRECT. The mode must be selected before
 * gg_start(); calling this function afterward returns GG_STATUS_ALREADY_STARTED.
 */
GG_API gg_status GG_CALL gg_set_callback_dispatch_mode(int32_t mode);

/*
 * In GG_CALLBACK_DISPATCH_QUEUED mode, executes queued send-command callbacks on the
 * calling thread. Waits up to timeout_ms for work when the queue is empty (0 = do not wait).
 * processed_count (optional) receives the number of executed callbacks.
 * gg_wait() also executes queued callbacks while it waits.
 * Concurrent gg_poll and gg_wait calls are safe: callbacks still run one at a time,
 * on whichever caller owns the pump.
 */
GG_API gg_status GG_CALL gg_poll(int32_t timeout_ms, int32_t* processed_count);

/* Writes 1 to running while the GG worker started by gg_start() is still running, otherwise 0. */
GG_API gg_status GG_CALL gg_is_running(int32_t* running);

/*
 * Handles one MCP JSON-RPC request (the body of a Streamable HTTP POST to /mcp)
 * without a network server. With GG started with --singleRequest each request may come
 * from a new short-lived process: requests other than initialize are then accepted
 * without a session created by this process.
 * body/body_len: the UTF-8 request bytes; body may be null only when body_len is 0. The body
 * is not NUL-terminated and may contain NUL bytes (such a body is not valid JSON: -32700).
 * session_id_utf8 (the Mcp-Session-Id header value) may be null or empty.
 * Waits until GG has loaded the module, then runs the request on a thread of a fixed-size
 * GG pool (calls beyond its size wait for a free thread). Send-command callbacks of the
 * request run on that GG thread in GG_CALLBACK_DISPATCH_DIRECT mode; in
 * GG_CALLBACK_DISPATCH_QUEUED mode the calling thread executes them while it waits, like
 * gg_wait(). Hosts that cannot execute code on foreign threads (PHP, ...) must select
 * GG_CALLBACK_DISPATCH_QUEUED before gg_start().
 * Must not be called from a send-command callback (returns GG_STATUS_INVALID_ARGUMENT).
 * Returns GG_STATUS_NOT_STARTED before gg_start() and after gg_stop(), and
 * GG_STATUS_START_FAILED (cause in gg_last_error()) when GG stopped during startup.
 * After gg_stop(), gg_wait() returns only when the running gg_mcp_handle calls have finished.
 * On GG_STATUS_OK response_out holds the HTTP status, the JSON-RPC response body and the
 * session and protocol header values; release it with gg_mcp_response_free(). On any other
 * status response_out is zeroed and owns nothing.
 * With --mcp=0 every call succeeds with status 404 and a JSON-RPC error body
 * (-32601, "MCP is disabled (--mcp=0)").
 */
GG_API gg_status GG_CALL gg_mcp_handle(
	const uint8_t* body,
	size_t body_len,
	const char* session_id_utf8,
	gg_mcp_response* response_out);

/*
 * Frees the buffers of a gg_mcp_response and zeroes it. Null-safe and idempotent.
 * Keeps gg_last_error().
 */
GG_API void GG_CALL gg_mcp_response_free(gg_mcp_response* response);
#ifdef __cplusplus
}
#endif
