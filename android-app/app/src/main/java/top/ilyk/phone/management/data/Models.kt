package top.ilyk.phone.management.data

data class UserProfile(
    val username: String = "",
    val balanceMinutes: Int = 0,
    val totalLogs: Int = 0,
    val todayAdd: Int = 0,
    val todaySub: Int = 0,
    val totalAdd: Int = 0,
    val totalSub: Int = 0,
)

data class TimeLog(
    val id: Long,
    val createdAt: Long,
    val operation: String, // "add" | "sub"
    val duration: Int,
    val note: String,
) {
    val isAdd: Boolean get() = operation == "add"
}

data class LogsPage(
    val logs: List<TimeLog>,
    val total: Int,
)

class ApiException(
    val code: Int,
    override val message: String,
    val unauthorized: Boolean = code == 401,
) : Exception(message)
