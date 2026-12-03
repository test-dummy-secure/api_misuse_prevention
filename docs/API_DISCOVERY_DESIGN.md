# API Discovery Design

The connected gateway is the only discovery source. The APISIX adapter retrieves registered route metadata and enriches it with service/upstream data when available.

The discovery service normalizes route IDs, paths, methods, hosts, labels, plugins, upstream data and descriptive metadata. Repeated syncs update records by gateway connection and external route ID. Checksums distinguish changed from unchanged records; missing routes are marked removed without hard deletion. Service/upstream retrieval failures are retained as warnings when route discovery succeeds.

Categories are suggestions derived from route and gateway metadata. Confidence and reasoning are recorded; manual mappings are not overwritten by later automatic suggestions. Exposure remains `unknown` unless explicit gateway metadata identifies it.
