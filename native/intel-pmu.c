#define _GNU_SOURCE
#include <drm/xe_drm.h>
#include <errno.h>
#include <fcntl.h>
#include <inttypes.h>
#include <limits.h>
#include <linux/perf_event.h>
#include <stddef.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/ioctl.h>
#include <sys/syscall.h>
#include <time.h>
#include <unistd.h>

enum { NO_EVENTS = 2, DENIED = 3, NO_SAMPLE = 4, BAD_ARGS = 64, MAX_GROUPS = 2048 };

struct snapshot {
    uint64_t count, enabled, running, values[2];
};

struct counter {
    int leader, member;
    struct snapshot before;
};

static int failure(void)
{
    return errno == EPERM || errno == EACCES ? DENIED : NO_EVENTS;
}

static int xe_engines(const char *path)
{
    const char *digits;
    if (!strncmp(path, "/dev/dri/renderD", 16)) digits = path + 16;
    else if (!strncmp(path, "/dev/dri/card", 13)) digits = path + 13;
    else return BAD_ARGS;
    if (!*digits || digits[strspn(digits, "0123456789")]) return BAD_ARGS;
    int device = open(path, O_RDONLY | O_CLOEXEC);
    if (device < 0) return failure();
    struct drm_xe_device_query query = { .query = DRM_XE_DEVICE_QUERY_ENGINES };
    if (ioctl(device, DRM_IOCTL_XE_DEVICE_QUERY, &query) < 0) return failure();
    size_t size = query.size;
    if (size < sizeof(struct drm_xe_query_engines) || size > 65536) return NO_EVENTS;
    struct drm_xe_query_engines *reply = calloc(1, size);
    if (!reply) return NO_SAMPLE;
    query.data = (uintptr_t)reply;
    if (ioctl(device, DRM_IOCTL_XE_DEVICE_QUERY, &query) < 0) return failure();
    if (query.size != size || reply->num_engines > (size - sizeof(*reply)) / sizeof(reply->engines[0])) return NO_EVENTS;
    for (uint32_t index = 0; index < reply->num_engines; index++) {
        const struct drm_xe_engine_class_instance *engine = &reply->engines[index].instance;
        printf("%u %u %u\n", engine->gt_id, engine->engine_class, engine->engine_instance);
    }
    free(reply);
    close(device);
    return 0;
}

static int take_number(const char **input, int base, char separator, uint64_t *number)
{
    const char *digits = base == 16 ? "0123456789abcdefABCDEF" : "0123456789";
    if (!**input || !strchr(digits, **input)) return 0;
    char *end;
    errno = 0;
    *number = strtoull(*input, &end, base);
    if (errno || *end != separator) return 0;
    *input = end + (separator != '\0');
    return 1;
}

static int open_counter(uint32_t type, int cpu, uint64_t config, int leader)
{
    struct perf_event_attr attr = {
        .type = type, .size = PERF_ATTR_SIZE_VER0, .config = config,
        .read_format = PERF_FORMAT_TOTAL_TIME_ENABLED | PERF_FORMAT_TOTAL_TIME_RUNNING,
    };
    if (leader == -1) attr.read_format |= PERF_FORMAT_GROUP;
    return (int)syscall(SYS_perf_event_open, &attr, -1, cpu, leader, PERF_FLAG_FD_CLOEXEC);
}

static int snapshot(const struct counter *counter, struct snapshot *result)
{
    size_t count = counter->member < 0 ? 1 : 2;
    size_t size = offsetof(struct snapshot, values) + count * sizeof(uint64_t);
    ssize_t received;
    do { received = read(counter->leader, result, size); } while (received < 0 && errno == EINTR);
    return received == (ssize_t)size && result->count == count;
}

static int sample(int count, char **specs)
{
    if (count < 1 || count > MAX_GROUPS) return BAD_ARGS;
    struct counter *counters = calloc((size_t)count, sizeof(*counters));
    if (!counters) return NO_SAMPLE;
    int status = NO_EVENTS, ready = 0;
    for (int index = 0; index < count; index++) {
        const char *input = specs[index];
        uint64_t type, cpu, config, total = 0;
        int paired = strchr(input, ':') != NULL;
        if (!take_number(&input, 10, '/', &type) || type > UINT32_MAX ||
            !take_number(&input, 10, '/', &cpu) || cpu > INT_MAX ||
            !take_number(&input, 16, paired ? ':' : '\0', &config) ||
            (paired && !take_number(&input, 16, '\0', &total))) return BAD_ARGS;
        struct counter *counter = &counters[index];
        counter->member = -1;
        counter->leader = open_counter((uint32_t)type, (int)cpu, config, -1);
        if (counter->leader < 0) {
            if (failure() == DENIED) status = DENIED;
            continue;
        }
        if (paired && (counter->member = open_counter((uint32_t)type, (int)cpu, total, counter->leader)) < 0) {
            if (failure() == DENIED) status = DENIED;
            close(counter->leader);
            counter->leader = -1;
            continue;
        }
        if (snapshot(counter, &counter->before)) ready++;
        else counter->before.count = 0;
    }
    if (!ready) return status;
    struct timespec interval = { .tv_nsec = 250000000 };
    while (nanosleep(&interval, &interval) < 0) if (errno != EINTR) return NO_SAMPLE;
    status = NO_SAMPLE;
    for (int index = 0; index < count; index++) {
        struct counter *counter = &counters[index];
        struct snapshot *before = &counter->before, after = {0};
        if (counter->leader < 0 || !before->count || !snapshot(counter, &after) || before->count != after.count) continue;
        if (after.running <= before->running || after.enabled <= before->enabled || after.values[0] < before->values[0]) continue;
        uint64_t running = after.running - before->running, total = 0;
        if (running > after.enabled - before->enabled) continue;
        if (after.count == 2) {
            if (after.values[1] <= before->values[1]) continue;
            total = after.values[1] - before->values[1];
        }
        printf("%d %" PRIu64 " %" PRIu64 " %" PRIu64 "\n", index, after.values[0] - before->values[0], running, total);
        status = 0;
    }
    free(counters);
    return status;
}

int main(int argc, char **argv)
{
    if (argc == 3 && !strcmp(argv[1], "xe-engines")) return xe_engines(argv[2]);
    if (argc >= 3 && !strcmp(argv[1], "sample")) return sample(argc - 2, argv + 2);
    return BAD_ARGS;
}
