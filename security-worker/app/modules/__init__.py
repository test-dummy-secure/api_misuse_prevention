"""Registry that maps stored security-test definitions to worker modules."""

from .authentication import AuthenticationModule
from .authorization import AuthorizationModule
from .bola_idor import BolaIdorModule
from .business_logic import BusinessLogicModule
from .data_exposure import DataExposureModule
from .gateway_policy import GatewayPolicyAuditModule
from .input_validation import InputValidationModule
from .rate_limit import RateLimitModule
from .security_configuration import SecurityConfigurationModule
from .zap_scan import ZapScanModule
from .base import SecurityModule
from ..models import Job

TEST_KEY_MODULES: dict[str, type[SecurityModule]] = {
    "BOLA_OBJECT_ACCESS": BolaIdorModule,
    "BROKEN_AUTH_TOKEN_HANDLING": AuthenticationModule,
    "OBJECT_PROPERTY_EXPOSURE": DataExposureModule,
    "RATE_LIMIT_POLICY": RateLimitModule,
    "BFLA_FUNCTION_ACCESS": AuthorizationModule,
    "SECURITY_CONFIG_REVIEW": SecurityConfigurationModule,
    "GATEWAY_POLICY_AUDIT": GatewayPolicyAuditModule,
    "BUSINESS_LOGIC_INVARIANTS": BusinessLogicModule,
    "INPUT_VALIDATION_REFLECTION": InputValidationModule,
}

CATEGORY_MODULES: dict[str, type[SecurityModule]] = {
    "authentication": AuthenticationModule,
    "authorization": AuthorizationModule,
    "bola_idor": BolaIdorModule,
    "business_logic": BusinessLogicModule,
    "data_exposure": DataExposureModule,
    "gateway_configuration": GatewayPolicyAuditModule,
    "input_validation": InputValidationModule,
    "rate_limiting": RateLimitModule,
    "security_configuration": SecurityConfigurationModule,
    "zap": ZapScanModule,
}


def select_module(job: Job) -> SecurityModule | None:
    """Return the module selected by a known test key or supported category."""
    key = job.test.key.strip()
    if key.lower().startswith("zap."):
        return ZapScanModule()

    module_type = TEST_KEY_MODULES.get(key.upper())
    if module_type is None:
        module_type = CATEGORY_MODULES.get(job.test.category.strip().lower())

    return module_type() if module_type is not None else None
